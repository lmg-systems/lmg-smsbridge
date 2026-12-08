// AT layer for the SIMCom A7670E: power, set-up, registration, PDU sending, delivery reports (§8).
#pragma once
#include <Arduino.h>
#include <functional>

class Modem {
public:
    enum Send { SENT, REFUSED, TIMEOUT };

    void begin();
    // Mobile data: the UART goes to the PPP/CMUX driver and the AT commands use its AT channel.
    void releaseUart();
    void useStream(Stream* s);
    void useUart();                     // back to the UART (when starting mobile data failed)
    bool powerOn();                     // power sequence + wait for *ATREADY and AT → OK
    bool setup(const String& simPin);   // §8.1; false if the SIM is not ready
    bool at(const String& cmd, String* resp = nullptr, uint32_t ms = 5000);
    void poll();                        // reads unsolicited lines (+CDS, +CMTI)
    bool refresh();                     // SIM, registration, operator, signal; true = can send
    Send sendPdu(const String& hex, int tpduLen, int& mr, String& error);
    void powerCycle();

    std::function<void(int mr, int status)> onReport;
    std::function<void()> onSms;        // an SMS was stored on the modem (+CMTI)
    std::function<void()> feed;         // keeps the watchdog fed during long waits

    // Last known state, for info and the status page.
    bool alive = false, simReady = false, registered = false, pinRejected = false;
    String simState = "unknown", model, revision, op, tech;
    String imei, iccid, smsc;           // read once (IMEI at set-up, the others when the SIM is ready)
    int csq = 99;
    // Serving LTE cell (AT+CPSI?), when on LTE: band "EUTRAN-BAND20" → 20; RSRP/RSRQ/RSSI in tenths of dB(m).
    struct Lte {
        bool valid = false;
        String mccmnc, tac;
        long cell = 0;
        int pci = 0, band = 0, earfcn = 0, rsrq10 = 0, rsrp10 = 0, rssi10 = 0, sinr = 0;
    } lte;
    int timeoutsInRow = 0;

    int rssiDbm() const { return csq == 99 ? 0 : -113 + 2 * csq; }
    int level() const;                  // 0–4, as Android reports it

private:
    String line_;
    bool cdsPending_ = false;
    bool handleUrc(const String& line);
    bool readLine(String& out, uint32_t until);
    void readCpsi();
};
