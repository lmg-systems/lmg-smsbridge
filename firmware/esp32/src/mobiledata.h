// Mobile data (docs/esp32-firmware.md §6.1): PPP through the A7670E, next to the SMS commands.
// The modem is switched to CMUX (3GPP TS 27.010): one virtual channel carries PPP, the other the AT
// commands and unsolicited lines that the Modem class already handles, so SMS, delivery reports and
// received messages keep working while the board is online over the mobile network.
#pragma once
#include <Arduino.h>
#include "modem.h"

namespace mobiledata {

// Starts PPP over CMUX; the modem must be set up and registered. On failure the modem is back on its
// UART, as before. Leaving CMUX again needs a restart of the board (the modem is reset at start).
bool start(Modem& m, const String& apn, String& error);
bool started();
bool up();          // PPP has an IPv4 address
String ip();
uint32_t downFor();  // ms since PPP was last up (or since start); 0 while up

}  // namespace mobiledata
