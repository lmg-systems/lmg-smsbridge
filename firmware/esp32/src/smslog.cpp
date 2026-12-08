#include "smslog.h"

namespace smslog {

static std::deque<Item> list;
static const unsigned MAX_TEXT = 320;

static void push(Item it) {
    if (it.text.length() > MAX_TEXT) it.text = it.text.substring(0, MAX_TEXT) + "…";
    list.push_back(it);
    while (list.size() > MAX_ITEMS) list.pop_front();
}

void sent(const String& id, const String& number, const String& text, const String& st) {
    push({true, id, number, text, st, millis()});
}

void received(const String& id, const String& number, const String& text) {
    for (auto& it : list) {
        if (!it.out && it.id == id) return;
    }
    push({false, id, number, text, "received", millis()});
}

void status(const String& id, const String& st) {
    for (auto it = list.rbegin(); it != list.rend(); ++it) {
        if (it->id == id) { it->status = st; return; }
    }
}

const std::deque<Item>& items() { return list; }

}  // namespace smslog
