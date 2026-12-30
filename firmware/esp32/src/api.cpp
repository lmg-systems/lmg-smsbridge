#include "api.h"
#include <ArduinoJson.h>
#include <esp_crt_bundle.h>
#include <esp_http_client.h>

struct Ctx {
    HttpResult* r;
};

uint32_t apiRequests = 0, apiConnections = 0;

static esp_err_t onEvent(esp_http_client_event_t* e) {
    Ctx* c = (Ctx*)e->user_data;
    if (e->event_id == HTTP_EVENT_ON_CONNECTED) {
        apiConnections++;
    } else if (e->event_id == HTTP_EVENT_ON_HEADER) {
        if (!strcasecmp(e->header_key, "Retry-After")) c->r->retryAfter = atoi(e->header_value);
        if (!strcasecmp(e->header_key, "Location")) c->r->location = e->header_value;
    } else if (e->event_id == HTTP_EVENT_ON_DATA && c->r->body.length() < 16384) {
        c->r->body.concat((const char*)e->data, e->data_len);
    }
    return ESP_OK;
}

// One client kept between requests: the connection stays open while the server keeps it alive, so a
// burst (report, then the next message) costs one TLS handshake. On mobile data that is most of the
// traffic. Closed after an error and when the board changes network (apiReset).
static esp_http_client_handle_t client = nullptr;
static String clientOrigin;  // scheme://host[:port] the client was made for
static bool clientUsed = false;  // a request on this client was answered: its connection may be open

static String originOf(const String& url) {
    int s = url.indexOf("://");
    int e = s < 0 ? -1 : url.indexOf('/', s + 3);
    return e < 0 ? url : url.substring(0, e);
}

void apiReset() {
    if (client) esp_http_client_cleanup(client);
    client = nullptr;
    clientOrigin = "";
    clientUsed = false;
}

static HttpResult postOnce(const String& base, const String& path, const String& json, const String& token, bool& reused);

// A kept connection the server has just closed fails at once (no answer read): then the same request
// goes again, once, on a new connection. Every device request may be repeated (protocol.md §3).
HttpResult apiPost(const String& base, const String& path, const String& json, const String& token) {
    bool reused = false;
    uint32_t t = millis();
    HttpResult r = postOnce(base, path, json, token, reused);
    // Only a quick failure: a request that waited for its time-out is not repeated (watchdog).
    if (r.code == 0 && reused && millis() - t < 5000) {
        Serial.printf("[api] kept connection closed by the server (%s): new connection\n", r.error.c_str());
        r = postOnce(base, path, json, token, reused);
    }
    return r;
}

static HttpResult postOnce(const String& base, const String& path, const String& json, const String& token, bool& reused) {
    HttpResult r;
    Ctx ctx{&r};
    String url = base + path;
    if (client && originOf(url) != clientOrigin) apiReset();
    if (!client) {
        esp_http_client_config_t c = {};
        c.url = url.c_str();
        c.method = HTTP_METHOD_POST;
        c.timeout_ms = 20000;
        c.disable_auto_redirect = true;
        c.event_handler = onEvent;
        c.buffer_size_tx = 1024;
        c.keep_alive_enable = true;  // TCP keep-alive: a dead connection is noticed
        if (url.startsWith("https://")) c.crt_bundle_attach = esp_crt_bundle_attach;
        client = esp_http_client_init(&c);
        if (!client) { r.error = "no memory"; return r; }
        clientOrigin = originOf(url);
        esp_http_client_set_header(client, "Content-Type", "application/json");
        esp_http_client_set_header(client, "Accept", "application/json");
        esp_http_client_set_header(client, "User-Agent", "LMG-smsBridge-ESP32/" FW_VERSION);
    } else {
        esp_http_client_set_url(client, url.c_str());
        esp_http_client_set_method(client, HTTP_METHOD_POST);
    }
    esp_http_client_set_user_data(client, &ctx);
    String auth;
    if (!token.isEmpty()) {
        auth = "Bearer " + token;
        esp_http_client_set_header(client, "Authorization", auth.c_str());
    } else {
        esp_http_client_delete_header(client, "Authorization");
    }
    esp_http_client_set_post_field(client, json.c_str(), json.length());
    apiRequests++;
    uint32_t conns = apiConnections;
    bool wasUsed = clientUsed;
    esp_err_t err = esp_http_client_perform(client);
    reused = wasUsed && apiConnections == conns;  // failed without opening a new connection
    if (err == ESP_OK) clientUsed = true;
    if (err == ESP_OK) r.code = esp_http_client_get_status_code(client);
    else r.error = esp_err_to_name(err);
    esp_http_client_set_post_field(client, nullptr, 0);  // json and auth are about to go
    if (!token.isEmpty()) esp_http_client_delete_header(client, "Authorization");
    if (err != ESP_OK) apiReset();
    return r;
}

String apiErrorText(const HttpResult& r) {
    if (r.code == 0) return "cannot reach the server (" + r.error + ")";
    JsonDocument d;
    if (!deserializeJson(d, r.body) && d["error"].is<const char*>()) return d["error"].as<String>();
    return "HTTP " + String(r.code);
}
