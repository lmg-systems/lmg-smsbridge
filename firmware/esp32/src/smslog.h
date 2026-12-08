// The last SMS sent and received, for the portal's SMS tab. Kept in memory only (lost on restart):
// the texts are personal data and the server already keeps its own record.
#pragma once
#include <Arduino.h>
#include <deque>

namespace smslog {

struct Item {
    bool out;          // sent (true) or received
    String id, number, text, status;
    uint32_t at;       // millis() when it happened
};

const size_t MAX_ITEMS = 30;

void sent(const String& id, const String& number, const String& text, const String& status);
void received(const String& id, const String& number, const String& text);  // ignored if already listed
void status(const String& id, const String& status);                        // the newest item with that id
const std::deque<Item>& items();                                            // oldest first

}  // namespace smslog
