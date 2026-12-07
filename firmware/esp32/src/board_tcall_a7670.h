// LILYGO T-Call A7670 V1.0 (ESP32-WROVER-E + SIMCom A7670E). Power-on sequence: docs/esp32-firmware.md §2.
#pragma once

#define BOARD_NAME "T-Call A7670"
static const int MODEM_RX = 25;      // ESP32 receives on 25 (modem TX)
static const int MODEM_TX = 26;
static const int MODEM_PWRKEY = 4;
static const int MODEM_RESET = 27;
static const int MODEM_DTR = 14;
static const int BOOT_BUTTON = 0;
static const long MODEM_BAUD = 115200;
