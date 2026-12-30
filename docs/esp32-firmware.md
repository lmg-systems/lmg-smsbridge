# ESP32 firmware — specification

Status: **built** (`firmware/esp32/`) · version `esp32-1.1.0`

An ESP32 board with a 4G (LTE Cat-1) modem can replace the Android phone as an
LMG-smsBridge sending device. To the server it is just another phone: it speaks the
same device protocol ([protocol.md §3](protocol.md)), so the server needs no change.

```
server ◀── HTTPS over Wi-Fi ── ESP32 ── UART / AT commands ── A7670E modem ── SMS ──▶ recipient
       ◀── or over mobile data (PPP through the same modem, §6.1; off by default)
```

## 1. Goals and non-goals

**Goals**

- Behave exactly like the Android app on the wire: pair, hello, next, status reports.
- Send any text the server accepts: GSM 7-bit or Unicode, single or multipart, never
  cutting a character between parts (same splitting as the server's `sms_split()`).
- Report `sent` / `failed` right after sending, and `delivered` / `undelivered` when the
  operator's delivery report arrives.
- Run unattended: start by itself on power-up, survive Wi-Fi, server and network outages,
  never lose a report, recover from a hung modem.
- Be set up without a computer: a configuration page served by the board itself.

**Non-goals (first version)**

- Voice calls, GNSS, camera, battery or solar features of some boards.
- Several SIM cards per board.

## 2. Hardware

| | Board A | Board B |
|---|---|---|
| Product | LILYGO **T-Call A7670 V1.0** (A7670E) | Waveshare **ESP32-S3 A7670E 4G** |
| MCU | ESP32 (ESP32-WROVER-E), 4 MB flash, 8 MB PSRAM | ESP32-S3R8, 16 MB flash, 8 MB PSRAM |
| Modem | SIMCom A7670E (LTE-FDD B1/B3/B5/B7/B8/B20, GSM 900/1800) | SIMCom **A7670E-FASE** (same bands) |
| SIM | nano-SIM | nano-SIM |
| Modem UART (ESP32 side) | TX **26**, RX **25** | from the Waveshare schematic (to fill in) |
| Modem control | PWRKEY **4**, RESET **27**, DTR **14**, RI **13** | from the Waveshare schematic (to fill in) |
| Status LED | board LED if present, else none | board LED |

Each board is one PlatformIO environment; pins and the modem power sequence live in a
`board_<name>.h` file, so a new board needs no change elsewhere.

**SMS support must be checked on each unit.** SIMCom ships A7670E versions without voice
and SMS (e.g. **A7670E-LNXY-UBL**). The firmware reads the module's revision at start-up
(`AT+CGMR`, `ATI`) and reports it in `info`; acceptance test T1 (§11) is sending one SMS.

**Board A as received (checked 2026-12-07):** `ATI` → Model **A7670E-FASE** (the variant with
voice and SMS; `+GCAP: +CGSM`), revision `A7670M7_V1.11.1`, `AT+CGMR` → `A011B09A7670M7_F`.
The label shows only the part number, so the model must be read with `ATI`.

**Power-on sequence that works on board A** (as in LilyGO's examples):

1. DTR (14) low.
2. RESET (27): high 100 ms, low 2600 ms, high.
3. UART at 115200, ESP32 RX = 25, TX = 26.
4. PWRKEY (4): **one** pulse, high 100 ms, then low. Do not pulse again while waiting: a
   second pulse can switch the modem off.
5. The modem announces `*ATREADY: 1` about 6.3 s later, then `+CPIN: …`.
6. Wait a few more seconds before SIM and network commands: right after `*ATREADY`, `ATI`
   and `AT+CPIN?` time out while the SIM is still being detected.

Power: a USB supply of at least 5 V / 2 A. LTE modems draw current peaks well above
1 A; a weak supply shows up as modem resets or brown-outs (logged, see §9).

## 3. Software stack

- **PlatformIO** with the **Arduino-ESP32 core 3.x** (ESP-IDF 5 underneath).
- **ArduinoJson 7** for the JSON bodies.
- **HTTPS** with `WiFiClientSecure` / `esp_http_client` and the **ESP-IDF certificate
  bundle** (Mozilla roots), so any server with a public certificate works without
  embedding its certificate. `http://` is allowed only when the configured address is
  on a private network (10/8, 172.16/12, 192.168/16, `.local`), for tests.
- **Own AT-command layer** for the modem (not TinyGSM): SMS goes in **PDU mode**, which
  TinyGSM does not offer for multipart and Unicode.
- Builds are reproducible and carry no local paths: `-ffile-prefix-map` in
  `build_flags`.

Repository layout:

```
firmware/esp32/
  platformio.ini            envs: tcall_a7670, waveshare_s3_a7670e
  src/
    main.cpp                start-up, main loop
    board_tcall_a7670.h     pins, power-on sequence
    board_waveshare_s3.h
    config.{h,cpp}          settings in NVS
    portal.cpp              configuration portal: access point, captive page, /api/… (JSON)
    portal_page.h           the page, gzipped (generated from portal/index.html by embed_portal.py)
    smslog.{h,cpp}          the last 30 SMS sent and received, in memory, for the portal
    api.{h,cpp}             device protocol (pair, hello, next, status)
    modem.{h,cpp}           AT layer, network registration, health
    sms_pdu.{h,cpp}         GSM 7-bit / UCS-2 encoding, splitting, PDU building/parsing
    reports.{h,cpp}         persistent queue of status reports
    led.{h,cpp}             status LED patterns
  portal/index.html         the configuration page (HTML, CSS and JS in one file)
  embed_portal.py           builds src/portal_page.h before each build
  release.py                after each build: dist/ with one flashable image, manifest, flasher page
  show_password.py          after upload: shows the set-up Wi-Fi name and factory password
  flasher/index.html        browser flasher (ESP Web Tools), copied into dist/
  test/                     host-side unit tests for sms_pdu (PlatformIO native env)
```

### 3.1 Flashing a board

Each build writes `firmware/esp32/dist/` (not in git): `lmg-smsbridge-esp32-<env>-<version>.bin`
(bootloader, partition table, boot selector and firmware in one image, written at address
0), `manifest-<env>.json` and the flasher page `index.html`. Three ways to flash:

1. **From the source**, with PlatformIO: in `firmware/esp32`,
   `pio run -e tcall_a7670 -t upload --upload-port /dev/cu.usbserial-XXXX`. At the end it
   shows the board's set-up Wi-Fi name, factory password and device key, for its label.
2. **With esptool only** (`pip install esptool`, no PlatformIO):
   `esptool --chip esp32 -p /dev/cu.usbserial-XXXX -b 460800 write-flash 0x0 lmg-smsbridge-esp32-tcall_a7670-1.1.0.bin`.
   Add `erase-flash` first for a new board. The password is then on the serial console.
3. **From the browser** (Chrome or Edge on a computer, nothing to install): open the
   flasher page served over https:// or from localhost (`python3 -m http.server -d dist`,
   then `http://localhost:8000/`), press *Install on the board*, then *Logs & console* →
   *Reset device* to read the password. Published on an https site, anyone can flash a
   board from it.

A new board then makes its own device key, name `lmg-smsbridge-xxxx` and factory password
on first start; it is set up and paired on the portal (§5).

## 4. Identity and stored settings

**Device key** (`device_key` in the protocol): `esp32-` + the first 16 hex characters of
SHA-256(factory MAC from eFuse). Stable across firmware updates, re-flashing and factory
resets, unique per chip. Shown on the configuration page and sent in `pair` and `hello`.

Settings live in **NVS** (namespace `smsbridge`):

| Key | Content |
|---|---|
| `wifi_n`, `ws0`…`ws4`, `wp0`…`wp4` | up to 5 Wi-Fi networks (name, password), in the order chosen on the page |
| `wifi_last` | index of the network that worked last (tried first) |
| `server` | base address, e.g. `https://sms.example.pt` or `https://example.pt/lmg-smsbridge` (no trailing slash) |
| `token` | device token from pairing (secret) |
| `name` | name of this device, shown on the server (default `lmg-smsbridge-<last 4 of key>`, like the host name) |
| `portal_pass` | password of the configuration page (generated on first start, see §5) |
| `sim_pin` | optional SIM PIN, if the card keeps one |
| `paused` | sending paused from the portal (§5) |
| `data_on`, `data_first`, `apn`, `data_poll` | mobile data (§6.1): on (default off), used before Wi-Fi (default no), APN (empty: the network's default), seconds between requests for work on mobile data (default 30, 10–600) |
| `factory`/`portal_pass` | the factory portal password, in its own namespace: kept by a factory reset (§5) |
| `reports` | pending status reports (see §7) |

Before 0.3.0 the board kept one network in `wifi_ssid`/`wifi_pass` and the default name
was `ESP32 <last 4>`: 0.3.0 moves the network into the list and renames a board that still
has the old default name. 1.1.0 does the same for `lg-smsbridge-<last 4>`, the default name
before the product became LMG-smsBridge; a name chosen on the page or the server is kept.
The set-up Wi-Fi becomes `LMG-smsBridge-XXXX` and the address `lmg-smsbridge-xxxx.local`.

NVS encryption is enabled when the board's flash encryption is on (optional, §10).

## 5. Setting up: the configuration portal

**When it opens**

- On first start (no Wi-Fi network and mobile data off, or no token stored).
- When `portal` is typed on the USB serial console (115200 baud), for development.
- When the **BOOT button is held for 5 seconds** while running (it closes again after 15
  minutes without use, or with "Close the set-up Wi-Fi").
- When there is no connection for 10 minutes in a row: no Wi-Fi, and no mobile data when it is
  on (it keeps retrying in the background, and the portal closes once a connection is back).

The board tries the saved networks in turn, 15 s each, starting with the one that worked
last; that order also covers hidden networks.

**How**

- The board starts a Wi-Fi access point `LMG-smsBridge-XXXX` (last 4 of the device key),
  WPA2 with the `portal_pass`, and a captive page at `http://192.168.4.1/`.
- The **factory password** is generated once, on the first start after flashing (10
  characters), and kept in its own NVS namespace `factory`, which a factory reset does not
  erase (a board flashed before 0.3.0 keeps the password it had). It is printed on the serial
  console at every start and shown at the end of flashing (`show_password.py`), to write on
  a label on the board. Only erasing the whole flash makes a new one. It is not derived
  from the MAC or the key: the code is public and the board broadcasts its MAC.
- `portal_pass` starts as the factory password and can be changed on the page. Holding
  BOOT for 15 seconds does a **factory reset**: erases all settings, including the token,
  and the portal password goes back to the factory one.
- On the home network the board also answers as **`http://lmg-smsbridge-xxxx.local/`**
  (mDNS) while the portal is open; its address is also in the router's list (host name
  `lmg-smsbridge-xxxx`), on the Wi-Fi tab and in `info` on the server's dashboard.

**The page** (English, one HTML file of about 10 KB gzipped, no outside resources) is laid
out like a phone, in the LMG-smsBridge colours: a **status bar** at the top (the browser's
clock, operator, signal bars, LTE/3G/2G, Wi-Fi strength, a dot for the server state:
green connected, amber waiting, red problem) and **five tabs** at the bottom. On a computer
it is drawn inside a phone frame; on a phone it fills the screen. It refreshes every 5 s.

| Tab | Shows | Changes |
|---|---|---|
| **Device** | name, device key, firmware, board, time running, free memory, last restart reason, set-up Wi-Fi name and when it closes | name (sends `hello` at once), set-up Wi-Fi password, close the set-up Wi-Fi, restart, factory reset |
| **Phone** | operator, registered, technology, signal (dBm, 0–4); on LTE: MCC-MNC, band, EARFCN, RSRP, RSRQ, SINR, cell (`AT+CPSI?`); SIM state, ICCID, SMS centre, PIN saved / refused; modem model, revision, IMEI; mobile data state and address | SIM PIN (tried within 15 s; a refused PIN is never tried again); mobile data on/off, which network first, APN, request interval on mobile data, with an estimate of the monthly use (§6.1) |
| **Wi-Fi** | the network in use, signal, IP, host name, MAC; saved networks (up to 5) | add a network (from the list found nearby or typed, for hidden ones), change its password, forget, move up |
| **Server** (LMG-smsBridge; the tab's icon is the brand mark) | server address, connection in use (Wi-Fi / mobile data), state, paired (name, alias), last contact, reports waiting, received-SMS forwarding, SMS sent since start, last problem | **pause / resume sending** (below); server address and pairing code (`XXXX-XXXX`, server dashboard → Pair a phone): pairs at once and shows the result or the server's error; unpair |
| **SMS** | the last 30 SMS sent and received since the device started (number, text, time, status: sent / delivered / undelivered / failed, received / forwarded / dropped) | — |

**Access and closing.** While the portal is open the page answers on the set-up Wi-Fi
(`192.168.4.1`) and also on the board's own address on the home network. On the set-up
Wi-Fi it needs no further password (joining took the portal password). From any other
network the browser asks for it (HTTP digest, user `admin`, password = `portal_pass`), so
others on the same network cannot open it. While the device works (paired, on Wi-Fi, not
stopped) the portal closes after **15 minutes without use**: a page load, any change, or
the page's 5-second refresh after the person touched the page counts as use; a hidden
browser tab does not refresh. While the device still needs settings, it stays open.

**Pause** (as in the Android app): the device stops asking for messages (`next`) and
keeps in touch with `hello` `{"paused": true}` every minute, so the server shows it as
paused and leaves its queue to other phones; delivery reports and received SMS still go to
the server. It is kept across restarts (`paused` in NVS) until resumed on the page.

The SMS list is kept **in memory only** (lost on restart): it holds personal data, and the
server keeps the full history. The page never shows the token, the Wi-Fi passwords or the
SIM PIN.

The page talks to the board through `/api/…`: `GET /api/state`, `/api/sms`, `/api/scan`
(JSON) and `POST` (form-encoded, answer `{"ok", "msg"}`) to `/api/name`, `/api/portalpass`,
`/api/pin`, `/api/wifi/add|del|up`, `/api/pair`, `/api/unpair`, `/api/pause` (`on=1|0`), `/api/close`,
`/api/restart`, `/api/reset`, `/api/scan`. Every other address redirects to the page
(captive portal).

## 6. Main loop (same behaviour as the Android app)

```
start → power modem → wait for SIM and network → connect Wi-Fi → hello
loop:
  send pending reports (oldest first); any of them not sent → back off, do NOT call next
  POST /device/v1/next  {app_version, info}
  message?  → note its id in NVS ("sending") → send it (§8) → queue report sent/failed
            → clear the note → send reports → ask again at once
  no message → wait retry_after seconds (server decides; default 5)
```

- **Never ask for work while a `sent` / `failed` report is still unsent.** The server reads a
  `next` from a device that still holds a message as "the answer that carried it was lost" and
  puts the message back in the queue for another device (`protocol.md` §3). Calling `next`
  with an unsent report would make that message go out twice.
- **Restart in the middle of a send.** On start, if the "sending" note is in NVS (power cut or
  watchdog reset after `AT+CMGS` began, before the report was queued), queue the report
  `uncertain` for that id, clear the note, and send it before the first `next`. The server then
  waits and applies the client's choice instead of handing the message to another device.

- `info` (≤ 255 characters), for the dashboard: `A7670E-FASE, up 3 d 4 h` (modem model
  first, then `no mobile network (SIM …)` when not registered, uptime, last reset reason once).
- `network`: `{"operator", "type", "signal": 0–4, "dbm": -71, "wifi_dbm": -58, "wifi_ip": "10.0.0.20"}`
  (operator from `AT+COPS?`, access technology, level and RSSI from `AT+CSQ`, Wi-Fi RSSI and
  the board's address on the home network): the dashboard shows bars, then a Wi-Fi fan with
  the address, with the dBm values as tooltips.
- `app_version`: `esp32-<firmware version>`.
- **Before asking for work**, the modem must be registered (`AT+CREG?` / `AT+CEREG?` =
  1 or 5) and the SIM ready. If not, the board does **not** call `next`, so it never takes
  a message it cannot send; other phones send it instead. It still sends pending reports.
  Because `next` carries the device's heartbeat, its "last contact" on the dashboard stops
  updating and the device turns grey, which tells the administrator it is out of service.
  It retries registration every 30 s.
- Waits are interruptible: a delivery report arriving during a wait is reported at once.

**HTTP answers**

| Answer | Action |
|---|---|
| 200 | as above |
| 401 | token no longer valid (device removed or paired again): forget the token, stop, open the portal |
| 403 `phone suspended` | keep the token; wait `retry_after` (default 60 s); status "suspended" |
| 403 `HTTPS required…` | the server address uses `http://`: stop with that error and open the portal (not "suspended") |
| 400 / 404 / 409 on a report | the server will never accept it (final, unknown, or a status an older server does not know): drop it |
| 429 | locked out after failed sign-ins: wait `Retry-After` |
| 301/302/307/308 | if the target is the same address on `https://`, switch to it once and store it; otherwise stop with the error "the server redirects to …" |
| network error, 5xx, timeout | back off 5, 10, 20, 40, 60 s (cap 60 s), then continue |

Time-outs: connect 15 s, whole request 20 s. One HTTPS connection is reused between
requests when the server allows keep-alive (closed after an error and when the board changes
network).

### 6.1 Mobile data (1.0.0)

Off by default. When it is on (Phone tab), the board can reach the server through the
modem's own LTE data connection instead of, or as well as, Wi-Fi.

- **How.** Once the modem is set up (§8.1) and registered, the firmware hands the UART to
  `esp_modem` (Arduino `PPP`), which switches the A7670E to **CMUX** (3GPP TS 27.010) and dials
  PPP on one virtual channel. The other channel carries the AT commands: the `Modem` class keeps
  working unchanged on it, unsolicited lines included (`+CMTI`, `+CDS`), so sending, delivery
  reports and received SMS behave as on the UART. Nothing else sends commands through
  `esp_modem` after the switch.
- **Which network.** By default Wi-Fi first: mobile data is used only while there is no Wi-Fi.
  "Mobile data first" does the opposite. The chosen one becomes lwIP's default route, with its
  own DNS servers (each network's are kept when it gets an address; on mobile data without any,
  1.1.1.1 and 8.8.8.8). Changing network closes the kept HTTPS connection.
- **APN.** Empty uses the network's default bearer; some operators need theirs. No user name or
  password (none of the usual consumer SIMs needs them).
- **Data use.** While on mobile data the board asks for work every `data_poll` seconds (default
  30) instead of the server's `retry_after`, and says `hello` no more often than that. While
  the server keeps the HTTPS connection open between requests (nginx does for 75 s by default)
  a request costs about 1.5 KB; a new TLS connection about 6 KB more (measured: 9 requests, 2
  connections in 4 minutes). At 30 s that is roughly 130 MB a month, or up to about 500 MB on
  a server that closes every connection; 60 s halves it. The page shows the range for the
  chosen interval and counts requests and new connections (Server tab). Messages still go at
  once.
- **Dashboard.** On mobile data `next` carries no `wifi_dbm` / `wifi_ip` and `info` ends with
  `on mobile data`, so the dashboard shows the device without the Wi-Fi fan.
- **Turning it on or off, or a new APN while on**, restarts the board: the modem is reset at
  start and set up for plain AT or for CMUX. Leaving CMUX without a reset is not attempted.
- **Recovery.** If starting fails, the modem is reset and set up again on the UART, and the
  board tries again two minutes later. If PPP has no address for 5 minutes while it is needed
  (mobile data first, or no Wi-Fi), or for 30 minutes while it is only standing by, the board
  restarts. A hung modem or a lost registration (§9) restarts the board instead of
  power-cycling the modem.

## 7. Status reports

- A report is `{id, status, error}`; statuses as in the protocol.
- Reports are written to NVS **before** they are sent, so a reset or power cut never
  loses one. Up to 200 pending reports; beyond that the oldest `delivered` /
  `undelivered` ones are dropped first (`sent` / `failed` matter more, they close leases).
- After a successful send of a report it is removed from NVS.

## 8. Sending an SMS

### 8.1 Modem set-up (at start and after every modem reset)

```
AT            → OK (retry up to 10 s after power-on)
ATE0          echo off
AT+CMEE=2     verbose errors
AT+CPIN?      READY (else: enter sim_pin if set; never retry a wrong PIN)
AT+CMGF=0     PDU mode
AT+CSMS=0     no acknowledgement needed for delivery reports (no AT+CNMA)
AT+CNMI=1,1,0,1,0   new SMS stored and notified (+CMTI); delivery reports as +CDS unsolicited
AT+CPMS="ME","ME","ME"
AT+CGMR / ATI module revision → info
```

On the A7670E-FASE (A011B09A7670M7_F) `AT+CNMI=2,1,0,1,0` is refused with
`+CMS ERROR: Operation not allowed`, whether `AT+CSMS` is 0 or 1: with `<ds>=1` the modem
only accepts `<mode>=1`. With `<mode>=1` an indication that arrives while the link is
busy (for example during `AT+CMGS`) is dropped, so a `+CDS` can be lost in that window;
the message then stays `sent`. If that turns out to matter, `AT+CNMI=2,1,0,2,0` (also
accepted) stores the report and announces it with `+CDSI: "SM",<index>`, to be read with
`AT+CMGR` and deleted.

### 8.2 Encoding and splitting (`sms_pdu`)

Must give **the same parts as the server** (`sms_split()` in `server/src/bootstrap.php`):

- **GSM 7-bit** when every character is in the GSM 03.38 basic or extension table;
  extension characters (`^ { } \ [ ~ ] | €` and form feed) cost 2 septets.
  One SMS: 160 septets; split: 153 septets per part.
- Otherwise **UCS-2**: 70 UTF-16 units in one SMS, 67 per part; a character outside the
  BMP (emoji) costs 2 units.
- A character (an extension pair, or a surrogate pair) is never cut between parts.
- Multipart messages carry a concatenation UDH (IEI 0x00, 8-bit reference — a counter
  kept in NVS, part n of N). Septets after a UDH are padded to the septet boundary.
- The text received from the server is UTF-8; invalid UTF-8 → report `failed`,
  `invalid text`.

### 8.3 Submitting

For each part, build an SMS-SUBMIT PDU: SMSC length 00 (use the SIM's SMSC), TP-MTI
SUBMIT, **TP-SRR = 1 on the last part only** (delivery report), TP-VPF relative
(validity 1 day), destination in international format (`+351…` → type 0x91), TP-DCS
0x00 (GSM) or 0x08 (UCS-2), UDHI set when split.

```
AT+CMGS=<TPDU length>   → wait for "> " (5 s)
<PDU hex> Ctrl-Z        → wait for +CMGS: <mr> then OK (up to 60 s per part)
```

- All parts OK → report `sent`. Remember `<mr>` of the last part with the message id
  (RAM table of the last 50 sent messages, also in NVS) to match its delivery report.
- Any part fails (`+CMS ERROR: n`, time-out, modem not answering) → report `failed`,
  `error` = `+CMS ERROR <n> <text>` (e.g. `+CMS ERROR 38 network out of order`) or
  `modem timeout`. Parts already sent are not retried (the server decides; see the
  duplicate note in protocol.md).
- Minimum 1 s between parts and between messages at modem level (the server's limits
  apply on top).

### 8.4 Delivery reports

On `+CDS: <len>` followed by the PDU: parse the SMS-STATUS-REPORT, take TP-MR and
TP-Status, find the message by TP-MR:

| TP-Status | Report |
|---|---|
| 0x00–0x1F | `delivered` |
| 0x20–0x3F | still trying — ignore (a final report may follow) |
| 0x40 and above | `undelivered`, `error` = `TP-Status 0x..` |

No `AT+CNMA` with `AT+CSMS=0` (tested on the A7670E). Unknown TP-MR → ignore and log.
This is the same mapping as the Android app.

### 8.5 Received SMS

Replies and other SMS sent to the board's SIM go to the server as the Android app sends them
(`POST /device/v1/inbound`, [protocol.md §3](protocol.md)):

- With `AT+CNMI=1,1,…` each SMS is stored on the modem and announced with `+CMTI`. The
  modem's storage is the queue: a message is deleted (`AT+CMGD`) only once the server lists
  it in `accepted`, so nothing is lost without network or across a restart.
- On `+CMTI`, at start and every 5 minutes, the board lists the stored messages
  (`AT+CMGL=4` in PDU mode, storages `ME` and `SM`), decodes each SMS-DELIVER (GSM 7-bit,
  UCS-2, named senders) and joins the parts of long messages (8- and 16-bit references).
  A long message with a part missing waits up to 30 minutes for it, then goes as it is.
- `id` = first 32 hex of SHA-256(`sender|operator time stamp in seconds|text`), as on
  Android; `from_e164` is the sender when the number is international, else empty (the
  server applies `default_country_code`); `sim` is 1.
- Up to 20 per request, after the pending status reports and before asking for work.
  `"inbound": false` in an answer (forwarding off for this device on the server): the stored
  messages are deleted without sending, as on Android.

## 9. Robustness

- **Task watchdog** on the main loop (60 s) and the modem task; a hang reboots the board.
- **Modem health**: if three AT commands in a row time out, or registration is lost for
  10 minutes, power-cycle the modem (PWRKEY / RESET) and run §8.1 again; after three
  failed power-cycles, reboot the board.
- **Brown-out and reset reason** are logged and sent in the next `info` once
  (e.g. `last reset: brownout`).
- **Wi-Fi**: auto-reconnect; the main loop does not call the server without a connection
  (Wi-Fi, or mobile data when it is on, §6.1).
- **Clock**: SNTP for TLS certificate validity; until the clock is set, HTTPS waits.
- **Memory**: no unbounded buffers; the largest message (1000 characters → at most
  15 parts) fits in a fixed buffer.

## 10. Security

- Token and Wi-Fi password only in NVS; never printed on the serial console (masked).
- Configuration portal behind WPA2 with `portal_pass`, and behind HTTP digest (user
  `admin`, `portal_pass`) from any other network; it closes after 15 minutes without use
  while the device works; it never shows the token, the Wi-Fi passwords or the SIM PIN.
- Optional, for production units: flash encryption + NVS encryption, and secure boot.
- Firmware updates (§12) only from HTTPS, image checked (signature) before switching.

## 11. Acceptance tests

| # | Test | Expected |
|---|---|---|
| T1 | Send "LMG-smsBridge test" to a mobile | arrives; server shows `sent`, then `delivered` |
| T2 | Unicode text "Olá! O seu código é 482913" | arrives intact; 1 part |
| T3 | 400-character GSM text | 3 parts joined on the phone; server counted 3 SMS |
| T4 | 75 characters with `ã` | 2 parts (UCS-2 67 + 8) |
| T5 | Text with `€` at a part boundary | `€` not cut |
| T6 | Invalid number (e.g. +351000) | `failed` with `+CMS ERROR …` |
| T7 | SIM removed while running | no `next` calls; device greys out on the dashboard; back to normal when re-inserted |
| T8 | Server down 5 min, then up | reports kept and sent afterwards; no message lost |
| T9 | Power cut right after a send | the `sent` report is sent after restart |
| T9b | Power cut during `AT+CMGS` (before `OK`) | after restart the report `uncertain` goes first; the message is not given to another device |
| T10 | Phone suspended on the dashboard | 403 handled, waits, keeps pairing; resumes after Resume |
| T11 | Phone removed on the dashboard | 401: token forgotten, portal opens |
| T12 | Pair again with a new code | same device record (alias and limits kept) |
| T13 | 24 h soak, one message every 10 minutes | no reset, no leak (free heap stable) |

Unit tests on the host (PlatformIO `native` env) for `sms_pdu`: encoding, splitting
against the server's expected parts, PDU bytes against known-good PDUs, status-report
parsing.

## 12. Later versions

- **Firmware updates over the air**: the board checks an update manifest (HTTPS) once a
  day or on demand from the portal; signed images; rollback if the new image does not
  reach the server within 5 minutes.

## 13. Open points

1. ~~Confirm SMS support of the bought A7670E unit~~ — it is an A7670E-FASE (with SMS);
   T1 passed (one SMS sent in text mode and received).
2. Waveshare ESP32-S3 A7670E pins (UART, PWRKEY, RESET) from its schematic.
3. ~~Whether `AT+CNMA` is needed for `+CDS` on the A7670E~~ — not with `AT+CSMS=0` and
   `AT+CNMI=1,1,0,1,0` (§8.1): the report arrived without it.
4. ~~Whether the operator returns delivery reports~~ — yes on the NOS network: `+CDS` with
   status 0 about 3 s after sending. Other operators may differ; without a report, `sent`
   is the last status.
