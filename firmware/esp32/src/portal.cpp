// Configuration portal (§5): the board's own Wi-Fi network "LG-smsBridge-XXXX" with a page at
// http://192.168.4.1/ to choose the Wi-Fi network, the server address, and pair with a code.
#include <DNSServer.h>
#include <WebServer.h>
#include <WiFi.h>
#include "app.h"
#include "config.h"
#include "reports.h"

static WebServer web(80);
static DNSServer dns;
static bool open_ = false, routes_ = false;
static uint32_t openedAt = 0, closeAt = 0;
static String why_;

static String esc(const String& s) {
    String o;
    for (char c : s) {
        if (c == '&') o += "&amp;";
        else if (c == '<') o += "&lt;";
        else if (c == '>') o += "&gt;";
        else if (c == '"') o += "&quot;";
        else o += c;
    }
    return o;
}

static String ago(uint32_t t) {
    if (!t) return "never";
    uint32_t s = (millis() - t) / 1000;
    if (s < 120) return String(s) + " s ago";
    if (s < 7200) return String(s / 60) + " min ago";
    return String(s / 3600) + " h ago";
}

static const char* CSS =
    "body{font:16px system-ui,sans-serif;margin:0;background:#f4f5f2;color:#1b1f1c}"
    "main{max-width:560px;margin:auto;padding:16px}h1{font-size:20px;margin:8px 0 4px}"
    "h2{font-size:16px;margin:0 0 10px}section{background:#fff;border-radius:10px;padding:14px;margin:12px 0;"
    "box-shadow:0 1px 2px #0002}label{display:block;font-size:14px;margin:10px 0 4px;color:#444}"
    "input,select{width:100%;box-sizing:border-box;padding:10px;font-size:16px;border:1px solid #bbb;border-radius:6px}"
    "button{margin-top:14px;padding:11px 16px;font-size:16px;border:0;border-radius:6px;background:#111;"
    "color:#7fd47f;border-bottom:4px solid #146C3A}button.plain{background:#fff;color:#111;border:1px solid #999}"
    "table{width:100%;border-collapse:collapse;font-size:14px}td{padding:4px 0;vertical-align:top}"
    "td:first-child{color:#666;width:40%}.msg{padding:10px;border-radius:6px;margin:12px 0}"
    ".ok{background:#e3f4e6}.bad{background:#fbe4e2}small{color:#666}";

static String page(const String& body) {
    return "<!doctype html><html><head><meta charset=utf-8><meta name=viewport content='width=device-width,"
           "initial-scale=1'><title>LG-smsBridge ESP32</title><style>" + String(CSS) + "</style></head><body><main>"
           "<h1>LG-smsBridge ESP32</h1><small>" + esc(deviceKey) + " · firmware " FW_VERSION "</small>" + body +
           "</main></body></html>";
}

static String statusTable() {
    String t = "<table>";
    auto row = [&](const char* k, const String& v) { t += "<tr><td>" + String(k) + "</td><td>" + esc(v) + "</td></tr>"; };
    row("Server", cfg.server.isEmpty() ? String("not set") : cfg.server);
    row("State", app.serverState + (app.stopped ? " (stopped: needs new settings)" : ""));
    row("Name", cfg.name + (cfg.alias.isEmpty() ? String("") : " (alias " + cfg.alias + ")"));
    row("Wi-Fi", WiFi.status() == WL_CONNECTED ? cfg.wifiSsid + ", " + String(WiFi.RSSI()) + " dBm, " +
                                                     WiFi.localIP().toString()
                                               : (cfg.wifiSsid.isEmpty() ? String("not set") : cfg.wifiSsid + ", not connected"));
    row("Modem", modem.model + " " + modem.revision);
    row("SIM", modem.simState);
    row("Mobile network", modem.registered ? modem.tech + " " + modem.op + ", " + String(modem.rssiDbm()) + " dBm"
                                           : String("not registered"));
    row("Last contact", ago(app.lastContact));
    row("Waiting reports", String(reports::pending().size()));
    row("SMS since start", String(app.sentToday));
    if (!app.lastError.isEmpty()) row("Last error", app.lastError);
    return t + "</table>";
}

static void showHome(const String& note = "", bool good = true) {
    String b;
    if (!note.isEmpty()) b += "<div class='msg " + String(good ? "ok" : "bad") + "'>" + esc(note) + "</div>";
    b += "<section><h2>Status</h2>" + statusTable() + "</section>";

    int n = WiFi.scanComplete();
    if (n == WIFI_SCAN_FAILED) { WiFi.scanNetworks(true); n = 0; }
    String opts;
    for (int i = 0; i < n; i++) {
        String s = WiFi.SSID(i);
        if (s.isEmpty() || opts.indexOf(">" + esc(s) + "<") >= 0) continue;
        opts += "<option" + String(s == cfg.wifiSsid ? " selected" : "") + ">" + esc(s) + "</option>";
    }
    if (n > 0) WiFi.scanDelete(), WiFi.scanNetworks(true);  // fresh list next time

    b += "<section><h2>Set up</h2><form method=post action=/save>"
         "<label>Wi-Fi network</label><input name=ssid list=nets value=\"" + esc(cfg.wifiSsid) +
         "\" autocomplete=off required><datalist id=nets>" + opts + "</datalist>"
         "<label>Wi-Fi password" + String(cfg.wifiPass.isEmpty() ? "" : " (leave empty to keep it)") +
         "</label><input name=pass type=password autocomplete=off>"
         "<label>Server address</label><input name=server type=url placeholder='https://example.com/lg-smsbridge' value=\"" +
         esc(cfg.server) + "\" required>"
         "<label>Pairing code <small>(server dashboard: Pair a phone)</small></label>"
         "<input name=code placeholder='XXXX-XXXX' autocomplete=off autocapitalize=characters>"
         "<label>Name of this device</label><input name=name value=\"" + esc(cfg.name) + "\" maxlength=60>"
         "<label>SIM PIN <small>(only if the card asks for one)</small></label>"
         "<input name=pin type=password inputmode=numeric autocomplete=off placeholder='" +
         String(cfg.simPin.isEmpty() ? "none" : "kept") + "'>"
         "<button>Save" + String(cfg.token.isEmpty() ? " and pair" : "") + "</button></form>"
         "<small>With a pairing code the device pairs at once. Without one, the settings are saved and the "
         "device keeps its pairing.</small></section>";

    b += "<section><h2>This page</h2><form method=post action=/portal>"
         "<label>New password for the set-up Wi-Fi <small>(at least 8 characters)</small></label>"
         "<input name=pp type=password minlength=8 autocomplete=off><button class=plain>Change password</button></form>"
         "<form method=post action=/close><button class=plain>Close the set-up Wi-Fi</button></form></section>";
    b += "<section><h2>Device</h2><form method=post action=/restart><button class=plain>Restart</button></form>"
         "<form method=post action=/unpair onsubmit=\"return confirm('Forget the pairing with the server?')\">"
         "<button class=plain>Unpair</button></form></section>";
    web.send(200, "text/html; charset=utf-8", page(b));
}

static void onSave() {
    String ssid = web.arg("ssid"), pass = web.arg("pass"), server = web.arg("server"), code = web.arg("code");
    String name = web.arg("name"), pin = web.arg("pin");
    ssid.trim(); server.trim(); code.trim(); name.trim(); pin.trim();
    while (server.endsWith("/")) server.remove(server.length() - 1);
    String bad = checkServerAddress(server);
    if (ssid.isEmpty()) return showHome("Choose a Wi-Fi network.", false);
    if (!bad.isEmpty()) return showHome("Server address: " + bad, false);
    bool wifiChanged = ssid != cfg.wifiSsid || (!pass.isEmpty() && pass != cfg.wifiPass);
    bool nameChanged = !name.isEmpty() && name != cfg.name;
    bool serverChanged = server != cfg.server;
    cfg.wifiSsid = ssid;
    if (!pass.isEmpty()) cfg.wifiPass = pass;
    cfg.server = server;
    if (!name.isEmpty()) cfg.name = name.substring(0, 60);
    if (!pin.isEmpty()) { cfg.simPin = pin; modem.pinRejected = false; }
    cfg.save();
    if (wifiChanged) {
        WiFi.disconnect();
        WiFi.begin(cfg.wifiSsid.c_str(), cfg.wifiPass.c_str());
    }
    if (!code.isEmpty()) {
        bool ok;
        String r = pairNow(code, ok);
        if (ok && why_ == "not set up") closeAt = millis() + 5UL * 60 * 1000;
        return showHome(r, ok);
    }
    if (serverChanged && !cfg.token.isEmpty()) {
        return showHome("Saved. The server address changed: a token from another server will be refused; "
                        "pair again with a code if needed.", true);
    }
    app.stopped = false;
    if (nameChanged) app.needHello = true;
    showHome(cfg.token.isEmpty() ? "Saved. Enter a pairing code to connect this device to the server." : "Saved.",
             !cfg.token.isEmpty());
}

static void routes() {
    web.on("/", HTTP_GET, [] { showHome(); });
    web.on("/save", HTTP_POST, onSave);
    web.on("/portal", HTTP_POST, [] {
        String p = web.arg("pp");
        if (p.length() < 8) return showHome("The password needs at least 8 characters.", false);
        cfg.portalPass = p;
        cfg.save();
        showHome("Saved. It applies the next time the set-up Wi-Fi opens.", true);
    });
    web.on("/close", HTTP_POST, [] {
        web.send(200, "text/html; charset=utf-8", page("<div class='msg ok'>The set-up Wi-Fi closes now. Hold the "
                                                       "BOOT button 5 seconds to open it again.</div>"));
        closeAt = millis() + 2000;
    });
    web.on("/restart", HTTP_POST, [] {
        web.send(200, "text/html; charset=utf-8", page("<div class='msg ok'>Restarting…</div>"));
        delay(500);
        ESP.restart();
    });
    web.on("/unpair", HTTP_POST, [] {
        cfg.token = "";
        cfg.alias = "";
        cfg.save();
        app.serverState = "not paired";
        showHome("Unpaired. Enter a pairing code to connect again.", true);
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
    String ssid = "LG-smsBridge-" + deviceKey.substring(deviceKey.length() - 4);
    WiFi.mode(WIFI_AP_STA);
    WiFi.softAPConfig(IPAddress(192, 168, 4, 1), IPAddress(192, 168, 4, 1), IPAddress(255, 255, 255, 0));
    WiFi.softAP(ssid.c_str(), cfg.portalPass.c_str());
    dns.start(53, "*", IPAddress(192, 168, 4, 1));
    if (!routes_) routes();
    web.begin();
    WiFi.scanNetworks(true);
    open_ = true;
    openedAt = millis();
    closeAt = 0;
    Serial.printf("[portal] open (%s): Wi-Fi %s, http://192.168.4.1/\n", why, ssid.c_str());
}

void portalClose() {
    if (!open_) return;
    web.stop();
    dns.stop();
    WiFi.softAPdisconnect(true);
    WiFi.mode(WIFI_STA);
    open_ = false;
    Serial.println("[portal] closed");
}

bool portalIsOpen() { return open_; }

void portalLoop() {
    if (!open_) return;
    dns.processNextRequest();
    web.handleClient();
    if (closeAt && (int32_t)(millis() - closeAt) >= 0) portalClose();
    // Opened because Wi-Fi was down: close once it is back and the device is paired.
    if (why_ == "no Wi-Fi for 10 minutes" && WiFi.status() == WL_CONNECTED && !cfg.token.isEmpty()) portalClose();
}
