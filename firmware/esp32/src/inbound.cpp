#include "inbound.h"
#include <SHA2Builder.h>
#include <map>
#include "sms_pdu.h"

namespace inbound {

static std::map<String, uint32_t> firstSeen;  // incomplete long messages: when first seen

// Same id as the Android app: sender, operator time stamp (s) and text.
String idOf(const String& from, long long sentAt, const String& text) {
    String src = from + "|" + String((long)sentAt) + "|" + text;
    SHA256Builder sha;
    sha.begin();
    sha.add((const uint8_t*)src.c_str(), src.length());
    sha.calculate();
    return sha.toString().substring(0, 32);
}

struct Part {
    smspdu::Deliver d;
    String mem;
    int index;
};

std::vector<InboundSms> collect(Modem& m) {
    std::vector<Part> parts;
    for (const char* mem : {"ME", "SM"}) {
        String r;
        if (!m.at(String("AT+CPMS=\"") + mem + "\"", &r, 5000)) continue;
        if (!m.at("AT+CMGL=4", &r, 20000)) continue;
        int pos = 0, index = -1;
        while (pos < (int)r.length()) {
            int nl = r.indexOf('\n', pos);
            String line = r.substring(pos, nl < 0 ? r.length() : nl);
            pos = nl < 0 ? r.length() : nl + 1;
            line.trim();
            if (line.startsWith("+CMGL:")) { index = line.substring(6).toInt(); continue; }
            if (index < 0 || line.isEmpty()) continue;
            smspdu::Deliver d = smspdu::parseDeliver(std::string(line.c_str()));
            if (d.ok) parts.push_back({d, mem, index});
            index = -1;
        }
    }
    m.at("AT+CPMS=\"ME\",\"ME\",\"ME\"");

    // Group the parts of long messages: same sender, reference and number of parts.
    std::map<String, std::vector<Part*>> groups;
    std::vector<InboundSms> out;
    for (auto& p : parts) {
        if (p.d.total <= 1) {
            InboundSms s;
            s.from = p.d.from.c_str();
            s.fromE164 = p.d.international ? s.from : "";
            s.text = p.d.text.c_str();
            s.sentAt = p.d.sentAt;
            s.slots.push_back({p.mem, p.index});
            out.push_back(s);
        } else {
            groups[String(p.d.from.c_str()) + "|" + p.d.ref + "|" + p.d.total].push_back(&p);
        }
    }
    std::map<String, uint32_t> seen;
    for (auto& g : groups) {
        auto& list = g.second;
        std::sort(list.begin(), list.end(), [](Part* a, Part* b) { return a->d.seq < b->d.seq; });
        bool complete = (int)list.size() >= list.front()->d.total;
        uint32_t since = firstSeen.count(g.first) ? firstSeen[g.first] : millis();
        seen[g.first] = since;
        if (!complete && millis() - since < 30UL * 60 * 1000) continue;
        InboundSms s;
        s.from = list.front()->d.from.c_str();
        s.fromE164 = list.front()->d.international ? s.from : "";
        s.sentAt = list.front()->d.sentAt;
        int last = 0;
        for (Part* p : list) {
            if (p->d.seq == last) { s.slots.push_back({p->mem, p->index}); continue; }  // duplicate part
            s.text += p->d.text.c_str();
            s.slots.push_back({p->mem, p->index});
            last = p->d.seq;
            s.parts++;
        }
        s.parts--;
        out.push_back(s);
    }
    firstSeen = seen;
    for (auto& s : out) s.id = idOf(s.from, s.sentAt, s.text);
    return out;
}

void remove(Modem& m, const InboundSms& s) {
    String current;
    for (auto& slot : s.slots) {
        if (slot.first != current) {
            m.at("AT+CPMS=\"" + slot.first + "\"");
            current = slot.first;
        }
        m.at("AT+CMGD=" + String(slot.second));
    }
    m.at("AT+CPMS=\"ME\",\"ME\",\"ME\"");
}

}  // namespace inbound
