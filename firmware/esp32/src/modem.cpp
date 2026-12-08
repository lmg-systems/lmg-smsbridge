#include "modem.h"
#include "board.h"
#include "sms_pdu.h"

static HardwareSerial Uart(1);
static Stream* io = &Uart;  // the UART, or the AT channel of the CMUX link while mobile data is on

void Modem::begin() {
    pinMode(MODEM_DTR, OUTPUT);
    digitalWrite(MODEM_DTR, LOW);
    pinMode(MODEM_RESET, OUTPUT);
    pinMode(MODEM_PWRKEY, OUTPUT);
    digitalWrite(MODEM_PWRKEY, LOW);
    Uart.setRxBufferSize(2048);
    Uart.begin(MODEM_BAUD, SERIAL_8N1, MODEM_RX, MODEM_TX);
}

void Modem::releaseUart() {
    Uart.end();
    line_ = "";
}

void Modem::useStream(Stream* s) {
    io = s;
    line_ = "";
    cdsPending_ = false;
}

void Modem::useUart() {
    begin();
    io = &Uart;
    line_ = "";
}

int Modem::level() const {
    if (csq == 99) return 0;
    if (csq >= 20) return 4;
    if (csq >= 15) return 3;
    if (csq >= 10) return 2;
    if (csq >= 3) return 1;
    return 0;
}

// Reads one line (without CR/LF) until the deadline; feeds unsolicited lines to handleUrc.
bool Modem::readLine(String& out, uint32_t until) {
    while ((int32_t)(millis() - until) < 0) {
        while (io->available()) {
            char c = (char)io->read();
            if (c == '\n') {
                String l = line_;
                line_ = "";
                l.trim();
                if (l.isEmpty()) continue;
                if (handleUrc(l)) continue;
                out = l;
                return true;
            }
            if (c != '\r' && line_.length() < 1024) line_ += c;
        }
        if (feed) feed();
        delay(2);
    }
    return false;
}

bool Modem::handleUrc(const String& l) {
    if (cdsPending_) {                     // the PDU line after "+CDS: <len>"
        cdsPending_ = false;
        smspdu::StatusReport r = smspdu::parseStatusReport(std::string(l.c_str()));
        Serial.printf("[modem] delivery report mr=%d status=0x%02X\n", r.mr, r.status);
        if (r.ok && onReport) onReport(r.mr, r.status);
        return true;
    }
    if (l.startsWith("+CDS:")) { cdsPending_ = true; return true; }
    if (l.startsWith("+CMTI:")) {          // an SMS stored on the modem: forwarded by the main loop
        Serial.println("[modem] SMS received");
        if (onSms) onSms();
        return true;
    }
    if (l.startsWith("*ATREADY") || l == "RDY" || l == "SMS DONE" || l == "PB DONE" || l.startsWith("+CGEV:")) return true;
    return false;
}

void Modem::poll() {
    while (io->available()) {
        String l;
        if (!readLine(l, millis() + 20)) break;
        // A line that is not a known unsolicited one, outside a command: ignore.
    }
}

bool Modem::at(const String& cmd, String* resp, uint32_t ms) {
    poll();
    io->print(cmd);
    io->print("\r");
    uint32_t until = millis() + ms;
    String l, all;
    while (readLine(l, until)) {
        if (l == cmd) continue;  // echo
        if (l == "OK") { if (resp) *resp = all; timeoutsInRow = 0; alive = true; return true; }
        if (l == "ERROR" || l.startsWith("+CME ERROR") || l.startsWith("+CMS ERROR")) {
            if (resp) *resp = all.isEmpty() ? l : all + "\n" + l;
            timeoutsInRow = 0;
            alive = true;
            return false;
        }
        if (!all.isEmpty()) all += "\n";
        all += l;
    }
    if (resp) *resp = all;
    timeoutsInRow++;
    return false;
}

bool Modem::powerOn() {
    digitalWrite(MODEM_RESET, HIGH);
    delay(100);
    digitalWrite(MODEM_RESET, LOW);
    delay(2600);
    digitalWrite(MODEM_RESET, HIGH);
    // One pulse only: a second one may switch the modem off.
    digitalWrite(MODEM_PWRKEY, LOW);
    delay(100);
    digitalWrite(MODEM_PWRKEY, HIGH);
    delay(100);
    digitalWrite(MODEM_PWRKEY, LOW);
    uint32_t t = millis();
    String boot;
    while (millis() - t < 30000 && boot.indexOf("*ATREADY") < 0) {
        while (io->available()) boot += (char)io->read();
        if (boot.length() > 512) boot = boot.substring(256);
        if (feed) feed();
        delay(5);
    }
    for (int i = 0; i < 20; i++) {
        if (at("AT", nullptr, 500)) {
            Serial.printf("[modem] on after %lu ms\n", (unsigned long)(millis() - t));
            alive = true;
            return true;
        }
    }
    Serial.println("[modem] no answer");
    alive = false;
    return false;
}

bool Modem::setup(const String& simPin) {
    String r;
    at("ATE0");
    at("AT+CMEE=2");
    if (at("ATI", &r)) {
        int i = r.indexOf("Model:");
        if (i >= 0) { model = r.substring(i + 6, r.indexOf('\n', i) < 0 ? r.length() : r.indexOf('\n', i)); model.trim(); }
    }
    if (at("AT+CGMR", &r)) { revision = r; revision.replace("+CGMR:", ""); revision.trim(); }
    if (imei.isEmpty() && at("AT+CGSN", &r)) {
        for (char c : r) if (isDigit(c)) imei += c;
        if (imei.length() != 15) imei = "";
    }
    // The SIM is still being detected for a few seconds after *ATREADY.
    for (int i = 0; i < 15; i++) {
        if (at("AT+CPIN?", &r, 9000) && r.indexOf("READY") >= 0) break;
        if (r.indexOf("SIM PIN") >= 0) {
            simState = "PIN required";
            if (simPin.isEmpty() || pinRejected) return false;
            if (!at("AT+CPIN=\"" + simPin + "\"", &r, 10000)) {
                pinRejected = true;  // never try a wrong PIN again
                simState = "wrong PIN";
                return false;
            }
            delay(3000);
            continue;
        }
        if (r.indexOf("PUK") >= 0) { simState = "PUK required"; return false; }
        delay(1000);
    }
    simReady = r.indexOf("READY") >= 0;
    simState = simReady ? "ready" : (r.indexOf("not inserted") >= 0 ? "no SIM" : "not ready");
    if (!simReady) return false;
    at("AT+CMGF=0");
    at("AT+CSMS=0");
    at("AT+CNMI=1,1,0,1,0");
    at("AT+CPMS=\"ME\",\"ME\",\"ME\"");
    at("AT+COPS=3,0");  // operator name in long alphanumeric form
    if (at("AT+CICCID", &r)) {
        iccid = "";
        for (char c : r.substring(r.indexOf(':') + 1)) if (isAlphaNumeric(c)) iccid += c;
    }
    if (at("AT+CSCA?", &r)) {
        int q1 = r.indexOf('"'), q2 = r.indexOf('"', q1 + 1);
        smsc = q1 >= 0 && q2 > q1 ? r.substring(q1 + 1, q2) : "";
    }
    refresh();
    return true;
}

bool Modem::refresh() {
    String r;
    if (at("AT+CPIN?", &r, 5000)) {
        simReady = r.indexOf("READY") >= 0;
        simState = simReady ? "ready" : "not ready";
    } else if (r.indexOf("not inserted") >= 0 || r.indexOf("SIM failure") >= 0) {
        simReady = false;
        simState = "no SIM";
    }
    bool reg = false;
    for (const char* c : {"AT+CEREG?", "AT+CREG?"}) {
        if (at(c, &r)) {
            int comma = r.indexOf(',');
            int st = comma >= 0 ? r.substring(comma + 1).toInt() : 0;
            if (st == 1 || st == 5) reg = true;
        }
    }
    registered = reg && simReady;
    if (at("AT+CSQ", &r)) csq = r.substring(r.indexOf(':') + 1).toInt();
    if (at("AT+COPS?", &r)) {
        int q1 = r.indexOf('"'), q2 = r.indexOf('"', q1 + 1);
        op = q1 >= 0 && q2 > q1 ? r.substring(q1 + 1, q2) : "";
        int act = r.substring(r.lastIndexOf(',') + 1).toInt();
        tech = q1 < 0 ? "" : act == 7 ? "LTE" : (act == 0 || act == 1 || act == 3) ? "2G" : "3G";
    }
    readCpsi();
    return registered;
}

// "+CPSI: LTE,Online,268-03,0x1A2B,12345678,123,EUTRAN-BAND20,6300,5,5,-94,-1050,-750,14"
// (system, state, MCC-MNC, TAC, cell id, PCI, band, EARFCN, DL bw, UL bw, RSRQ, RSRP, RSSI, SINR);
// the A7670E answers "…,EUTRAN-BAND1,300,5,0,7,45,53,-4" (indices, see below).
void Modem::readCpsi() {
    String r;
    lte.valid = false;
    if (!at("AT+CPSI?", &r) || r.indexOf("LTE") < 0) return;
    String f[14];
    int n = 0, start = r.indexOf(':') + 1;
    while (n < 14) {
        int c = r.indexOf(',', start);
        f[n++] = (c < 0 ? r.substring(start) : r.substring(start, c));
        f[n - 1].trim();
        if (c < 0) break;
        start = c + 1;
    }
    if (n < 14 || f[1] != "Online") return;
    lte.mccmnc = f[2];
    lte.tac = f[3];
    lte.cell = f[4].toInt();
    lte.pci = f[5].toInt();
    int b = f[6].lastIndexOf("BAND");
    lte.band = b >= 0 ? f[6].substring(b + 4).toInt() : 0;
    lte.earfcn = f[7].toInt();
    int rsrq = f[10].toInt(), rsrp = f[11].toInt(), rssi = f[12].toInt();
    if (rsrp >= 0) {
        // The A7670E gives 3GPP TS 36.133 indices: RSRP n → -141 + n dBm, RSRQ n → -20 + n/2 dB
        // (lower bounds), RSSI n → -110 + n dBm (as AT+CESQ on this modem).
        lte.rsrp10 = (rsrp - 141) * 10;
        lte.rsrq10 = rsrq * 5 - 200;
        lte.rssi10 = (rssi - 110) * 10;
    } else {  // other SIMCom modems: tenths of dB(m)
        lte.rsrq10 = rsrq;
        lte.rsrp10 = rsrp;
        lte.rssi10 = rssi;
    }
    lte.sinr = f[13].toInt();
    lte.valid = true;
    static bool logged = false;
    if (!logged) { logged = true; Serial.printf("[modem] %s\n", r.c_str()); }
}

Modem::Send Modem::sendPdu(const String& hex, int tpduLen, int& mr, String& error) {
    poll();
    io->printf("AT+CMGS=%d\r", tpduLen);
    uint32_t until = millis() + 5000;
    bool prompt = false;
    while (!prompt && (int32_t)(millis() - until) < 0) {
        while (io->available()) {
            char c = (char)io->read();
            if (c == '>') { prompt = true; break; }
            if (c == '\n') {
                String l = line_;
                line_ = "";
                l.trim();
                if (l.startsWith("+CMS ERROR") || l == "ERROR") { error = l; return REFUSED; }
                if (!l.isEmpty()) handleUrc(l);
            } else if (c != '\r') line_ += c;
        }
        if (feed) feed();
        delay(2);
    }
    if (!prompt) {
        io->write(0x1B);  // leave the prompt if it came late
        error = "modem timeout";
        timeoutsInRow++;
        return TIMEOUT;
    }
    line_ = "";
    io->print(hex);
    io->write(0x1A);
    until = millis() + 60000;
    String l;
    mr = -1;
    while (readLine(l, until)) {
        if (l.startsWith("+CMGS:")) { mr = l.substring(6).toInt(); continue; }
        if (l == "OK") { timeoutsInRow = 0; return SENT; }
        if (l.startsWith("+CMS ERROR") || l == "ERROR") {
            error = l;
            error.replace(":", "");
            return REFUSED;
        }
    }
    error = "modem timeout";
    timeoutsInRow++;
    return TIMEOUT;
}

void Modem::powerCycle() {
    Serial.println("[modem] power cycle");
    alive = simReady = registered = false;
    powerOn();
}
