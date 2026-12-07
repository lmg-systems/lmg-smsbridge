// Received SMS (docs/protocol.md §3 "Incoming SMS"): they stay on the modem until the server accepts
// them, so the modem's storage is the queue and nothing is lost without network or after a restart.
#pragma once
#include <Arduino.h>
#include <vector>
#include "modem.h"

struct InboundSms {
    String id, from, fromE164, text;
    long long sentAt = 0;
    int parts = 1;
    std::vector<std::pair<String, int>> slots;  // (storage, index) of each part on the modem
};

namespace inbound {
// Messages stored on the modem, long ones joined. A long message with a part missing waits up to
// 30 minutes for it, then goes as it is.
std::vector<InboundSms> collect(Modem& m);
void remove(Modem& m, const InboundSms& s);
String idOf(const String& from, long long sentAt, const String& text);
}  // namespace inbound
