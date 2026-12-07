// Pins and modem power sequence of the board this build is for (one PlatformIO environment per board).
#pragma once
#if defined(BOARD_TCALL_A7670)
#include "board_tcall_a7670.h"
#else
#error "No board selected: build with -DBOARD_TCALL_A7670 (see platformio.ini)"
#endif
