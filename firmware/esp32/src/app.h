// State shared by the main loop and the configuration portal.
#pragma once
#include <Arduino.h>
#include "modem.h"

struct AppState {
    String lastError;          // last problem, for the status page
    String serverState = "not paired";
    uint32_t lastContact = 0;  // millis() of the last answer from the server (0 = none)
    bool stopped = false;      // waiting for new settings (token refused, http refused, redirect elsewhere)
    bool needHello = true;
    bool inbound = true;       // the server forwards received SMS for this device
    uint32_t sentToday = 0;
    String resetReason;        // why the board last restarted, if not a normal power-on
    String net;                // the connection in use: "Wi-Fi", "mobile data" or "" (none)
    String dataError;          // why mobile data could not start
};

extern AppState app;
extern Modem modem;

void service();                        // one pass of background work: watchdog, modem, portal, button
void waitMs(uint32_t ms);              // waits while doing background work; a delivery report ends it early
bool connectWifi(uint32_t timeoutMs);  // joins one of the saved networks (used by pairing)
void wifiChanged();
void factoryReset();                   // erases every setting and restarts                    // the list of networks changed: start again from the first
bool clockSet();
bool online();                         // a network to reach the server (Wi-Fi or mobile data)
String pairNow(const String& code, bool& ok);
String infoLine();

void portalOpen(const char* why);
void portalClose();
bool portalIsOpen();
void portalLoop();
