#include "reports.h"
#include <ArduinoJson.h>
#include <Preferences.h>
#include <algorithm>
#include <memory>

namespace reports {

static const size_t MAX_REPORTS = 200, MAX_MRS = 50;
static std::vector<Report> list;
static std::vector<std::pair<int, String>> mrs;
static Preferences p;

static void saveList() {
    JsonDocument d;
    JsonArray a = d.to<JsonArray>();
    for (auto& r : list) {
        JsonArray e = a.add<JsonArray>();
        e.add(r.id);
        e.add(r.status);
        e.add(r.error);
    }
    String s;
    serializeJson(d, s);
    p.begin("reports", false);
    p.putBytes("list", s.c_str(), s.length());
    p.end();
}

static void saveMrs() {
    JsonDocument d;
    JsonArray a = d.to<JsonArray>();
    for (auto& m : mrs) {
        JsonArray e = a.add<JsonArray>();
        e.add(m.first);
        e.add(m.second);
    }
    String s;
    serializeJson(d, s);
    p.begin("reports", false);
    p.putBytes("mrs", s.c_str(), s.length());
    p.end();
}

static String readBlob(const char* key) {
    size_t n = p.getBytesLength(key);
    if (n == 0) return "";
    std::unique_ptr<char[]> b(new char[n + 1]);
    p.getBytes(key, b.get(), n);
    b[n] = 0;
    return String(b.get());
}

void load() {
    p.begin("reports", true);
    String l = readBlob("list"), m = readBlob("mrs");
    p.end();
    JsonDocument d;
    list.clear();
    if (!l.isEmpty() && !deserializeJson(d, l)) {
        for (JsonArray e : d.as<JsonArray>()) list.push_back({e[0].as<String>(), e[1].as<String>(), e[2].as<String>()});
    }
    mrs.clear();
    if (!m.isEmpty() && !deserializeJson(d, m)) {
        for (JsonArray e : d.as<JsonArray>()) mrs.push_back({e[0].as<int>(), e[1].as<String>()});
    }
}

void add(const String& id, const String& status, const String& error) {
    if (list.size() >= MAX_REPORTS) {
        // Drop the oldest delivered/undelivered first: sent/failed close leases and matter more.
        auto it = std::find_if(list.begin(), list.end(),
                               [](const Report& r) { return r.status == "delivered" || r.status == "undelivered"; });
        list.erase(it != list.end() ? it : list.begin());
    }
    list.push_back({id, status, error.substring(0, 250)});
    saveList();
}

const std::vector<Report>& pending() { return list; }

void removeFirst() {
    if (list.empty()) return;
    list.erase(list.begin());
    saveList();
}

String sendingNote() {
    p.begin("reports", true);
    String s = p.getString("sending", "");
    p.end();
    return s;
}

void setSendingNote(const String& id) {
    p.begin("reports", false);
    if (id.isEmpty()) p.remove("sending");
    else p.putString("sending", id);
    p.end();
}

void rememberMr(int mr, const String& id) {
    if (mr < 0) return;
    for (size_t i = 0; i < mrs.size(); i++) if (mrs[i].first == mr) { mrs.erase(mrs.begin() + i); break; }
    mrs.push_back({mr, id});
    if (mrs.size() > MAX_MRS) mrs.erase(mrs.begin());
    saveMrs();
}

String idForMr(int mr, bool forget) {
    for (size_t i = 0; i < mrs.size(); i++) {
        if (mrs[i].first != mr) continue;
        String id = mrs[i].second;
        if (forget) { mrs.erase(mrs.begin() + i); saveMrs(); }
        return id;
    }
    return "";
}

}  // namespace reports
