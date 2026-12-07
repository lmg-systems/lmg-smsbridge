#include "sms_pdu.h"
#include <algorithm>

namespace smspdu {

static const uint32_t NONE = 0xFFFFFFFF;

// GSM 03.38 basic table, by code (0x1B is the escape to the extension table).
static const uint32_t BASIC[128] = {
    0x40,  0xA3,  0x24,  0xA5,  0xE8,  0xE9,  0xF9,  0xEC,  0xF2,  0xC7,  0x0A,  0xD8,  0xF8,  0x0D,  0xC5,  0xE5,
    0x394, 0x5F,  0x3A6, 0x393, 0x39B, 0x3A9, 0x3A0, 0x3A8, 0x3A3, 0x398, 0x39E, NONE,  0xC6,  0xE6,  0xDF,  0xC9,
    0x20,  0x21,  0x22,  0x23,  0xA4,  0x25,  0x26,  0x27,  0x28,  0x29,  0x2A,  0x2B,  0x2C,  0x2D,  0x2E,  0x2F,
    0x30,  0x31,  0x32,  0x33,  0x34,  0x35,  0x36,  0x37,  0x38,  0x39,  0x3A,  0x3B,  0x3C,  0x3D,  0x3E,  0x3F,
    0xA1,  0x41,  0x42,  0x43,  0x44,  0x45,  0x46,  0x47,  0x48,  0x49,  0x4A,  0x4B,  0x4C,  0x4D,  0x4E,  0x4F,
    0x50,  0x51,  0x52,  0x53,  0x54,  0x55,  0x56,  0x57,  0x58,  0x59,  0x5A,  0xC4,  0xD6,  0xD1,  0xDC,  0xA7,
    0xBF,  0x61,  0x62,  0x63,  0x64,  0x65,  0x66,  0x67,  0x68,  0x69,  0x6A,  0x6B,  0x6C,  0x6D,  0x6E,  0x6F,
    0x70,  0x71,  0x72,  0x73,  0x74,  0x75,  0x76,  0x77,  0x78,  0x79,  0x7A,  0xE4,  0xF6,  0xF1,  0xFC,  0xE0,
};

// Extension table: code after the escape, character.
static const uint32_t EXT[][2] = {
    {0x0A, 0x0C}, {0x14, '^'}, {0x28, '{'}, {0x29, '}'}, {0x2F, '\\'},
    {0x3C, '['},  {0x3D, '~'}, {0x3E, ']'}, {0x40, '|'}, {0x65, 0x20AC},
};

static int basicCode(uint32_t cp) {
    for (int i = 0; i < 128; i++) if (BASIC[i] == cp) return i;
    return -1;
}

static int extCode(uint32_t cp) {
    for (auto& e : EXT) if (e[1] == cp) return (int)e[0];
    return -1;
}

bool isGsm(uint32_t cp) { return basicCode(cp) >= 0 || extCode(cp) >= 0; }

bool utf8Decode(const std::string& s, std::vector<uint32_t>& cps, std::vector<size_t>* offsets) {
    cps.clear();
    if (offsets) offsets->clear();
    size_t i = 0, n = s.size();
    while (i < n) {
        uint8_t c = (uint8_t)s[i];
        uint32_t cp;
        int extra;
        if (c < 0x80) { cp = c; extra = 0; }
        else if ((c & 0xE0) == 0xC0) { cp = c & 0x1F; extra = 1; }
        else if ((c & 0xF0) == 0xE0) { cp = c & 0x0F; extra = 2; }
        else if ((c & 0xF8) == 0xF0) { cp = c & 0x07; extra = 3; }
        else return false;
        if (i + extra >= n && extra > 0) return false;  // truncated sequence
        for (int k = 1; k <= extra; k++) {
            uint8_t cc = (uint8_t)s[i + k];
            if ((cc & 0xC0) != 0x80) return false;
            cp = (cp << 6) | (cc & 0x3F);
        }
        static const uint32_t MIN[] = {0, 0x80, 0x800, 0x10000};
        if (cp < MIN[extra] || cp > 0x10FFFF || (cp >= 0xD800 && cp <= 0xDFFF)) return false;
        if (offsets) offsets->push_back(i);
        cps.push_back(cp);
        i += extra + 1;
    }
    if (offsets) offsets->push_back(n);
    return true;
}

Split split(const std::string& text) {
    Split r;
    std::vector<uint32_t> cps;
    std::vector<size_t> off;
    if (!utf8Decode(text, cps, &off)) return r;
    r.ok = true;
    for (uint32_t cp : cps) if (!isGsm(cp)) { r.gsm = false; break; }
    auto cost = [&](uint32_t cp) { return r.gsm ? (extCode(cp) >= 0 ? 2 : 1) : (cp > 0xFFFF ? 2 : 1); };
    const int single = r.gsm ? 160 : 70, per = r.gsm ? 153 : 67;
    for (uint32_t cp : cps) r.units += cost(cp);
    if (cps.empty()) return r;
    if (r.units <= single) { r.parts.push_back(text); return r; }
    size_t start = 0;
    int used = 0;
    for (size_t i = 0; i < cps.size(); i++) {
        int c = cost(cps[i]);
        if (used + c > per) {
            r.parts.push_back(text.substr(off[start], off[i] - off[start]));
            start = i;
            used = 0;
        }
        used += c;
    }
    r.parts.push_back(text.substr(off[start], off[cps.size()] - off[start]));
    return r;
}

static void hexByte(std::string& h, uint8_t b) {
    static const char* d = "0123456789ABCDEF";
    h += d[b >> 4];
    h += d[b & 15];
}

bool buildSubmit(const std::string& to, const std::string& partUtf8, bool gsm, bool requestReport,
                 int ref, int total, int seq, Pdu& out) {
    std::string digits;
    bool intl = false;
    for (size_t i = 0; i < to.size(); i++) {
        char c = to[i];
        if (c == '+' && i == 0) intl = true;
        else if (c >= '0' && c <= '9') digits += c;
        else if (c == ' ' || c == '-') continue;
        else return false;
    }
    if (digits.empty() || digits.size() > 20) return false;
    if (total < 1 || total > 255 || seq < 1 || seq > total) return false;

    std::vector<uint8_t> t;
    // SMS-SUBMIT, validity period relative, report request, user data header when split.
    t.push_back(0x01 | 0x10 | (requestReport ? 0x20 : 0) | (total > 1 ? 0x40 : 0));
    t.push_back(0x00);  // TP-MR: set by the modem
    t.push_back((uint8_t)digits.size());
    t.push_back(intl ? 0x91 : 0x81);
    for (size_t i = 0; i < digits.size(); i += 2) {
        uint8_t lo = digits[i] - '0', hi = i + 1 < digits.size() ? digits[i + 1] - '0' : 0x0F;
        t.push_back((uint8_t)(hi << 4 | lo));
    }
    t.push_back(0x00);                 // TP-PID
    t.push_back(gsm ? 0x00 : 0x08);    // TP-DCS
    t.push_back(0xA7);                 // TP-VP: 24 hours

    std::vector<uint8_t> udh;
    if (total > 1) udh = {0x05, 0x00, 0x03, (uint8_t)ref, (uint8_t)total, (uint8_t)seq};

    std::vector<uint32_t> cps;
    if (!utf8Decode(partUtf8, cps)) return false;
    if (gsm) {
        std::vector<uint8_t> sept;
        for (uint32_t cp : cps) {
            int b = basicCode(cp);
            if (b >= 0) { sept.push_back((uint8_t)b); continue; }
            int e = extCode(cp);
            if (e < 0) return false;
            sept.push_back(0x1B);
            sept.push_back((uint8_t)e);
        }
        size_t headerSeptets = udh.empty() ? 0 : (udh.size() * 8 + 6) / 7;
        size_t udl = headerSeptets + sept.size();
        if (udl > 160) return false;
        std::vector<uint8_t> ud((udl * 7 + 7) / 8, 0);
        for (size_t i = 0; i < udh.size(); i++) ud[i] = udh[i];
        size_t bit = headerSeptets * 7;
        for (uint8_t s : sept) {
            for (int b = 0; b < 7; b++, bit++)
                if (s >> b & 1) ud[bit / 8] |= (uint8_t)(1 << (bit % 8));
        }
        t.push_back((uint8_t)udl);
        t.insert(t.end(), ud.begin(), ud.end());
    } else {
        std::vector<uint8_t> ud(udh);
        for (uint32_t cp : cps) {
            if (cp > 0xFFFF) {
                uint32_t v = cp - 0x10000;
                uint16_t hi = 0xD800 | (v >> 10), lo = 0xDC00 | (v & 0x3FF);
                ud.push_back(hi >> 8); ud.push_back(hi & 0xFF);
                ud.push_back(lo >> 8); ud.push_back(lo & 0xFF);
            } else {
                ud.push_back(cp >> 8); ud.push_back(cp & 0xFF);
            }
        }
        if (ud.size() > 140) return false;
        t.push_back((uint8_t)ud.size());
        t.insert(t.end(), ud.begin(), ud.end());
    }
    out.hex = "00";
    for (uint8_t b : t) hexByte(out.hex, b);
    out.tpduLen = (int)t.size();
    return true;
}

static bool hexToBytes(const std::string& hex, std::vector<uint8_t>& b) {
    b.clear();
    if (hex.size() % 2) return false;
    for (size_t i = 0; i < hex.size(); i += 2) {
        int v = 0;
        for (int k = 0; k < 2; k++) {
            char c = hex[i + k];
            v <<= 4;
            if (c >= '0' && c <= '9') v |= c - '0';
            else if (c >= 'A' && c <= 'F') v |= c - 'A' + 10;
            else if (c >= 'a' && c <= 'f') v |= c - 'a' + 10;
            else return false;
        }
        b.push_back((uint8_t)v);
    }
    return true;
}

static StatusReport parseFrom(const std::vector<uint8_t>& b, size_t i) {
    StatusReport r;
    if (i + 3 > b.size() || (b[i] & 0x03) != 0x02) return r;  // TP-MTI must be SMS-STATUS-REPORT
    i++;
    int mr = b[i++];
    size_t raDigits = b[i++];
    i += 1 + (raDigits + 1) / 2;  // type of address + digits
    i += 7 + 7;                   // TP-SCTS, TP-DT
    if (i >= b.size()) return r;
    r.ok = true;
    r.mr = mr;
    r.status = b[i];
    return r;
}

StatusReport parseStatusReport(const std::string& hex) {
    std::vector<uint8_t> b;
    if (!hexToBytes(hex, b) || b.empty()) return {};
    // With the SMSC address first (as +CDS gives it in PDU mode), else the bare TPDU.
    size_t smsc = (size_t)b[0] + 1;
    if (smsc < b.size()) {
        StatusReport r = parseFrom(b, smsc);
        if (r.ok) return r;
    }
    return parseFrom(b, 0);
}

}  // namespace smspdu

// ---------------------------------------------------------------- received SMS

namespace smspdu {

std::string utf8Encode(uint32_t cp) {
    std::string o;
    if (cp < 0x80) o += (char)cp;
    else if (cp < 0x800) { o += (char)(0xC0 | cp >> 6); o += (char)(0x80 | (cp & 0x3F)); }
    else if (cp < 0x10000) {
        o += (char)(0xE0 | cp >> 12); o += (char)(0x80 | (cp >> 6 & 0x3F)); o += (char)(0x80 | (cp & 0x3F));
    } else {
        o += (char)(0xF0 | cp >> 18); o += (char)(0x80 | (cp >> 12 & 0x3F));
        o += (char)(0x80 | (cp >> 6 & 0x3F)); o += (char)(0x80 | (cp & 0x3F));
    }
    return o;
}

// Septets packed from bit `startBit` of `d`.
static std::string decodeGsm(const std::vector<uint8_t>& d, size_t startBit, size_t septets) {
    std::string o;
    bool esc = false;
    for (size_t k = 0; k < septets; k++) {
        size_t bit = startBit + k * 7;
        if (bit + 7 > d.size() * 8) break;  // past the data
        uint8_t v = 0;
        for (int b = 0; b < 7; b++, bit++) {
            if (bit / 8 >= d.size()) break;
            if (d[bit / 8] >> (bit % 8) & 1) v |= (uint8_t)(1 << b);
        }
        if (esc) {
            esc = false;
            uint32_t cp = ' ';
            for (auto& e : EXT) if (e[0] == v) cp = e[1];
            o += utf8Encode(cp);
        } else if (v == 0x1B) {
            esc = true;
        } else {
            o += utf8Encode(BASIC[v]);
        }
    }
    return o;
}

static int bcd(uint8_t b) { return (b & 0x0F) * 10 + (b >> 4); }

static long long daysFromCivil(int y, int m, int d) {  // days since 1970-01-01
    y -= m <= 2;
    int era = (y >= 0 ? y : y - 399) / 400;
    int yoe = y - era * 400;
    int doy = (153 * (m + (m > 2 ? -3 : 9)) + 2) / 5 + d - 1;
    int doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    return (long long)era * 146097 + doe - 719468;
}

Deliver parseDeliver(const std::string& hex) {
    Deliver r;
    std::vector<uint8_t> b;
    if (!hexToBytes(hex, b) || b.empty()) return r;
    size_t i = (size_t)b[0] + 1;  // SMSC address
    if (i + 2 > b.size()) return r;
    uint8_t fo = b[i++];
    if ((fo & 0x03) != 0x00) return r;  // TP-MTI must be SMS-DELIVER
    bool udhi = fo & 0x40;
    size_t oaDigits = b[i++];
    uint8_t toa = b[i++];
    size_t oaBytes = (oaDigits + 1) / 2;
    if (i + oaBytes + 10 > b.size()) return r;
    if ((toa & 0x70) == 0x50) {  // alphanumeric
        std::vector<uint8_t> a(b.begin() + i, b.begin() + i + oaBytes);
        r.from = decodeGsm(a, 0, oaDigits * 4 / 7);
        r.named = true;
    } else {
        r.international = (toa & 0x70) == 0x10;
        if (r.international) r.from = "+";
        for (size_t k = 0; k < oaDigits; k++) {
            uint8_t v = k % 2 ? b[i + k / 2] >> 4 : b[i + k / 2] & 0x0F;
            if (v <= 9) r.from += (char)('0' + v);
            else if (v == 0x0A) r.from += '*';
            else if (v == 0x0B) r.from += '#';
        }
    }
    i += oaBytes;
    i++;  // TP-PID
    uint8_t dcs = b[i++];
    // TP-SCTS: year, month, day, hour, minute, second, time zone in quarters of an hour
    int yy = bcd(b[i]), Y = yy >= 70 ? 1900 + yy : 2000 + yy, M = bcd(b[i + 1]), D = bcd(b[i + 2]);
    int h = bcd(b[i + 3]), mi = bcd(b[i + 4]), s = bcd(b[i + 5]);
    uint8_t tzb = b[i + 6];
    int tz = (tzb & 0x07) * 10 + (tzb >> 4);
    if (tzb & 0x08) tz = -tz;
    r.sentAt = daysFromCivil(Y, M, D) * 86400 + h * 3600 + mi * 60 + s - tz * 15 * 60;
    i += 7;
    size_t udl = b[i++];
    std::vector<uint8_t> ud(b.begin() + i, b.end());

    int alphabet = 0;  // 0 GSM, 1 8-bit, 2 UCS-2
    if ((dcs & 0xC0) == 0x00 || (dcs & 0xC0) == 0x40) alphabet = (dcs >> 2) & 0x03;
    else if ((dcs & 0xF0) == 0xF0) alphabet = (dcs >> 2) & 0x01;
    else if ((dcs & 0xF0) == 0xE0) alphabet = 2;

    size_t headerBytes = 0;
    if (udhi && !ud.empty()) {
        headerBytes = (size_t)ud[0] + 1;
        for (size_t k = 1; k + 1 < headerBytes && k + 1 < ud.size();) {
            uint8_t iei = ud[k], len = ud[k + 1];
            if (iei == 0x00 && len == 3 && k + 4 < ud.size()) {
                r.ref = ud[k + 2]; r.total = ud[k + 3]; r.seq = ud[k + 4];
            } else if (iei == 0x08 && len == 4 && k + 5 < ud.size()) {
                r.ref = ud[k + 2] << 8 | ud[k + 3]; r.total = ud[k + 4]; r.seq = ud[k + 5];
            }
            k += 2 + len;
        }
        if (r.total < 1 || r.seq < 1 || r.seq > r.total) { r.total = 1; r.seq = 1; r.ref = -1; }
    }
    if (alphabet == 0) {
        size_t headerSeptets = (headerBytes * 8 + 6) / 7;
        if (udl < headerSeptets) return r;
        r.text = decodeGsm(ud, headerSeptets * 7, udl - headerSeptets);
    } else if (alphabet == 2) {
        size_t end = std::min(udl, ud.size());
        for (size_t k = headerBytes; k + 1 < end; k += 2) {
            uint32_t u = ud[k] << 8 | ud[k + 1];
            if (u >= 0xD800 && u <= 0xDBFF && k + 3 < end) {
                uint32_t lo = ud[k + 2] << 8 | ud[k + 3];
                if (lo >= 0xDC00 && lo <= 0xDFFF) { u = 0x10000 + ((u - 0xD800) << 10) + (lo - 0xDC00); k += 2; }
            }
            if (u >= 0xD800 && u <= 0xDFFF) u = 0xFFFD;
            r.text += utf8Encode(u);
        }
    } else {  // 8-bit data: keep printable ASCII
        for (size_t k = headerBytes; k < std::min(udl, ud.size()); k++) r.text += ud[k] >= 0x20 && ud[k] < 0x7F ? (char)ud[k] : '?';
    }
    r.ok = true;
    return r;
}

}  // namespace smspdu
