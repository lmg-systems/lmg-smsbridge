// SMS encoding without Arduino: splitting (same parts as the server's sms_split()), SMS-SUBMIT PDUs,
// SMS-STATUS-REPORT parsing. docs/esp32-firmware.md §8.2–8.4. Tested on the host: pio test -e native.
#pragma once
#include <cstdint>
#include <string>
#include <vector>

namespace smspdu {

struct Split {
    bool ok = false;                 // false: the text is not valid UTF-8
    bool gsm = true;                 // GSM 7-bit, else UCS-2
    int units = 0;                   // septets (GSM) or UTF-16 units (UCS-2)
    std::vector<std::string> parts;  // UTF-8 text of each part
};

struct Pdu {
    std::string hex;  // what follows AT+CMGS: SMSC "00" + TPDU, in hex
    int tpduLen = 0;  // the length AT+CMGS wants (TPDU octets, without the SMSC byte)
};

struct StatusReport {
    bool ok = false;
    int mr = -1;      // TP-MR of the message it is about
    int status = -1;  // TP-Status
};

bool utf8Decode(const std::string& s, std::vector<uint32_t>& cps, std::vector<size_t>* offsets = nullptr);
bool isGsm(uint32_t cp);
Split split(const std::string& text);

// to: "+351…" (international) or digits only. ref/total/seq: concatenation (total 1 = single SMS).
bool buildSubmit(const std::string& to, const std::string& partUtf8, bool gsm, bool requestReport,
                 int ref, int total, int seq, Pdu& out);

// The PDU of +CDS (hex). With or without the leading SMSC address.
StatusReport parseStatusReport(const std::string& hex);

// A received SMS (SMS-DELIVER), as AT+CMGL / AT+CMGR give it in PDU mode (with the SMSC address).
struct Deliver {
    bool ok = false;
    std::string from;       // "+351…" for international numbers, digits, or the sender's name
    bool international = false;
    bool named = false;     // alphanumeric sender (operator, bank)
    long long sentAt = 0;   // operator time stamp, Unix seconds (UTC)
    std::string text;       // UTF-8
    int ref = -1, total = 1, seq = 1;  // concatenation; total 1 = not split
};

Deliver parseDeliver(const std::string& hex);
std::string utf8Encode(uint32_t cp);

}  // namespace smspdu
