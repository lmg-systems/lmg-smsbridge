// Device protocol over HTTPS (docs/protocol.md §3): pair, hello, next, status reports.
#pragma once
#include <Arduino.h>

struct HttpResult {
    int code = 0;        // 0 = no answer (network, TLS, time-out)
    String body, location, error;
    int retryAfter = -1; // Retry-After header, seconds
};

HttpResult apiPost(const String& base, const String& path, const String& json, const String& token);
extern uint32_t apiRequests, apiConnections;  // since start: a new connection costs a TLS handshake
void apiReset();  // closes the kept connection (network changed, settings changed)
String apiErrorText(const HttpResult& r);  // the server's {"error": …} or a short description
