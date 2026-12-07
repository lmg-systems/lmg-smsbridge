// Status reports waiting to reach the server, kept in NVS before they are sent (§7), the "sending"
// note (§6) and the table that matches delivery reports (TP-MR) to message ids (§8.3).
#pragma once
#include <Arduino.h>
#include <vector>

struct Report {
    String id, status, error;
};

namespace reports {
void load();
void add(const String& id, const String& status, const String& error = "");
const std::vector<Report>& pending();
void removeFirst();

String sendingNote();                  // id of a message whose send began and was not reported
void setSendingNote(const String& id); // "" clears it

void rememberMr(int mr, const String& id);
String idForMr(int mr, bool forget);
}  // namespace reports
