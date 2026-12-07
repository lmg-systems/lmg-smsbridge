#include "api.h"
#include <ArduinoJson.h>
#include <esp_crt_bundle.h>
#include <esp_http_client.h>

struct Ctx {
    HttpResult* r;
};

static esp_err_t onEvent(esp_http_client_event_t* e) {
    Ctx* c = (Ctx*)e->user_data;
    if (e->event_id == HTTP_EVENT_ON_HEADER) {
        if (!strcasecmp(e->header_key, "Retry-After")) c->r->retryAfter = atoi(e->header_value);
        if (!strcasecmp(e->header_key, "Location")) c->r->location = e->header_value;
    } else if (e->event_id == HTTP_EVENT_ON_DATA && c->r->body.length() < 16384) {
        c->r->body.concat((const char*)e->data, e->data_len);
    }
    return ESP_OK;
}

HttpResult apiPost(const String& base, const String& path, const String& json, const String& token) {
    HttpResult r;
    Ctx ctx{&r};
    String url = base + path;
    esp_http_client_config_t c = {};
    c.url = url.c_str();
    c.method = HTTP_METHOD_POST;
    c.timeout_ms = 20000;
    c.disable_auto_redirect = true;
    c.event_handler = onEvent;
    c.user_data = &ctx;
    c.buffer_size_tx = 1024;
    if (url.startsWith("https://")) c.crt_bundle_attach = esp_crt_bundle_attach;
    esp_http_client_handle_t h = esp_http_client_init(&c);
    if (!h) { r.error = "no memory"; return r; }
    esp_http_client_set_header(h, "Content-Type", "application/json");
    esp_http_client_set_header(h, "Accept", "application/json");
    esp_http_client_set_header(h, "User-Agent", "LG-smsBridge-ESP32/" FW_VERSION);
    String auth;
    if (!token.isEmpty()) {
        auth = "Bearer " + token;
        esp_http_client_set_header(h, "Authorization", auth.c_str());
    }
    esp_http_client_set_post_field(h, json.c_str(), json.length());
    esp_err_t err = esp_http_client_perform(h);
    if (err == ESP_OK) r.code = esp_http_client_get_status_code(h);
    else r.error = esp_err_to_name(err);
    esp_http_client_cleanup(h);
    return r;
}

String apiErrorText(const HttpResult& r) {
    if (r.code == 0) return "cannot reach the server (" + r.error + ")";
    JsonDocument d;
    if (!deserializeJson(d, r.body) && d["error"].is<const char*>()) return d["error"].as<String>();
    return "HTTP " + String(r.code);
}
