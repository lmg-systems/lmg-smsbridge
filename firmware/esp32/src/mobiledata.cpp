#include "mobiledata.h"
#include <PPP.h>
#include <freertos/stream_buffer.h>
#include "board.h"
#include "cxx_include/esp_modem_api.hpp"
#include "esp_private/c_api_wrapper.hpp"

namespace {

// The AT channel of the CMUX link as an Arduino Stream, for the Modem class. Bytes from the modem
// arrive on esp_modem's receive task and wait in a stream buffer; writes go out as CMUX frames.
class AtChannel : public Stream {
public:
    bool attach(std::shared_ptr<esp_modem::DTE> d) {
        dte_ = std::move(d);
        if (!rx_) rx_ = xStreamBufferCreate(4096, 1);
        if (!rx_ || !dte_) return false;
        // Takes the AT channel's reads for good: nothing else sends commands through esp_modem after
        // the switch to CMUX (on_read keeps the DTE's command lock for this task).
        dte_->on_read([this](uint8_t* data, size_t len) {
            if (data && len) xStreamBufferSend(rx_, data, len, 0);
            return esp_modem::command_result::TIMEOUT;  // keep receiving
        });
        return true;
    }
    int available() override { return (peek_ >= 0 ? 1 : 0) + (int)xStreamBufferBytesAvailable(rx_); }
    int read() override {
        if (peek_ >= 0) { int c = peek_; peek_ = -1; return c; }
        uint8_t c;
        return xStreamBufferReceive(rx_, &c, 1, 0) == 1 ? c : -1;
    }
    int peek() override {
        if (peek_ < 0) {
            uint8_t c;
            if (xStreamBufferReceive(rx_, &c, 1, 0) == 1) peek_ = c;
        }
        return peek_;
    }
    size_t write(uint8_t c) override { return write(&c, 1); }
    size_t write(const uint8_t* b, size_t n) override {
        return dte_->send(const_cast<uint8_t*>(b), n, 0) < 0 ? 0 : n;
    }
    void flush() override {}

private:
    std::shared_ptr<esp_modem::DTE> dte_;
    StreamBufferHandle_t rx_ = nullptr;
    int peek_ = -1;
};

AtChannel at;
bool started_ = false;
uint32_t lastUp = 0;

}  // namespace

namespace mobiledata {

bool start(Modem& m, const String& apn, String& error) {
    if (started_) return true;
    Serial.printf("[data] starting mobile data (APN %s)\n", apn.isEmpty() ? "network default" : apn.c_str());
    if (m.feed) m.feed();
    m.releaseUart();
    PPP.setApn(apn.c_str());
    PPP.setPins(MODEM_TX, MODEM_RX);
    bool ok = PPP.begin(PPP_MODEM_SIM7600, 1, MODEM_BAUD);
    if (m.feed) m.feed();
    if (ok) ok = PPP.mode(ESP_MODEM_MODE_CMUX);
    if (m.feed) m.feed();
    auto* wrap = ok ? reinterpret_cast<esp_modem_dce_wrap*>(PPP.handle()) : nullptr;
    if (ok && (!wrap || !at.attach(wrap->dte))) ok = false;
    if (!ok) {
        error = "the modem did not start mobile data";
        Serial.printf("[data] %s\n", error.c_str());
        PPP.end();
        m.useUart();
        m.powerCycle();  // CMUX may be half set up: a reset brings the modem back to plain AT
        return false;
    }
    m.useStream(&at);
    started_ = true;
    lastUp = millis();
    Serial.println("[data] CMUX up; waiting for an IP address");
    return true;
}

bool started() { return started_; }

bool up() {
    bool u = started_ && PPP.connected() && PPP.hasIP();
    if (u) lastUp = millis();
    return u;
}

String ip() { return up() ? PPP.localIP().toString() : String(""); }

uint32_t downFor() { return !started_ || up() ? 0 : millis() - lastUp; }

}  // namespace mobiledata
