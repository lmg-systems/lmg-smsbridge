# LMG-smsBridge

An SMS gateway that sends through your own SIM card, in an Android phone or a small ESP32
board with a 4G modem, with no third-party service in the path. Replies come back the same
way. Any application that talks to a Kannel-style HTTP gateway, or to a simple JSON API, can
use it — for example to send one-time codes without a commercial SMS provider.

```
client ──HTTP (Kannel sendsms or JSON)──▶ server (PHP + SQLite or MariaDB) ◀──polls── Android app or ESP32 board ──SMS──▶ recipient
```

- `server/` — PHP 8.1+ with SQLite or MariaDB/MySQL. Queue, client API, phone API, admin page,
  integration guide (`/docs`).
- `android/` — the phone app (Kotlin, Android 8+).
- `firmware/esp32/` — firmware for a LilyGO T-Call A7670E board, which works as a phone
  (`docs/esp32-firmware.md`).
- `docs/protocol.md` — the three interfaces: Kannel, JSON and the phone's.
- `docs/inbound-sms.md` — receiving replies and incoming SMS.

## Server on cPanel

The server can have a host name of its own (A) or live in a folder of an existing site (B).
Either way, only one small folder is reachable from the web; the code, the configuration
and the database stay outside it.

### A. On its own subdomain

1. **Subdomain** (e.g. `sms.example.pt`) with AutoSSL. Upload the `server/` folder to
   `/home/ACCOUNT/lmg-smsbridge/server` and point the subdomain's document root to
   `/home/ACCOUNT/lmg-smsbridge/server/public`. Only `public/` is reachable from the web.
2. **Database** — see [Database](#database) below.
3. **Configuration:** copy `server/config.example.php` to `server/config.php` and fill in
   the database. Keep the secrets out of git.
4. **Cron** — see [Cron](#cron) below:
   `* * * * * php /home/ACCOUNT/lmg-smsbridge/server/bin/cron.php`
5. **First visit** — see [First visit](#first-visit) below.

### B. In a folder of an existing site (e.g. `https://example.pt/lmg-smsbridge/`)

1. Upload the **contents** of `server/` (without `tests/`) to `/home/ACCOUNT/lmg-smsbridge/`,
   outside `public_html`, and create `/home/ACCOUNT/lmg-smsbridge/var/` (permissions 700)
   for the database.
2. In the site, create `public_html/lmg-smsbridge/` with only two files:
   - `index.php`, which loads the code from outside the web root:
     ```php
     <?php
     require '/home/ACCOUNT/lmg-smsbridge/public/index.php';
     ```
   - `.htaccess`:
     ```apache
     # If a Python/Node app (Passenger) is mounted at the site root, turn it off here.
     PassengerEnabled off
     Options -Indexes
     <IfModule mod_rewrite.c>
         RewriteEngine On
         RewriteBase /lmg-smsbridge/
         RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
         RewriteCond %{REQUEST_FILENAME} !-f
         RewriteRule ^ index.php [L,QSA]
     </IfModule>
     ```
     Drop the `PassengerEnabled` line if the site is plain PHP or static.
3. **Configuration:** `/home/ACCOUNT/lmg-smsbridge/config.php` (permissions 600), for example
   with SQLite:
   ```php
   <?php
   return [
       'db' => ['dsn' => 'sqlite:/home/ACCOUNT/lmg-smsbridge/var/smsbridge.sqlite'],
       'timezone' => 'Europe/Lisbon',
   ];
   ```
4. **Cron:** `* * * * * php /home/ACCOUNT/lmg-smsbridge/bin/cron.php`
5. **First visit** at `https://example.pt/lmg-smsbridge/admin`. All addresses then live under
   the folder: `…/lmg-smsbridge/cgi-bin/sendsms`, `…/lmg-smsbridge/api/v1/messages`,
   `…/lmg-smsbridge/docs`, and the phone pairs with `https://example.pt/lmg-smsbridge`.

### Database

- **SQLite** (simplest; enough for a gateway of one or a few phones): a file in a folder
  outside the web root that PHP can write to — `'dsn' => 'sqlite:/home/ACCOUNT/…/smsbridge.sqlite'`.
  PHP needs the `pdo_sqlite` extension (standard on cPanel).
- **MariaDB/MySQL:** *MySQL Databases* → create a database and a user with all privileges
  on it — `'dsn' => 'mysql:host=localhost;dbname=…;charset=utf8mb4'`, with `user` and `password`.

The tables are created, and later updated, on the first request: no shell is needed.

### Cron

`bin/cron.php` does the server's housekeeping. Run it **every minute** (*cPanel → Cron Jobs*):

1. **Queue:** a message a phone took but did not report within 2 minutes goes back to the
   queue (after 3 tries it fails); a message that waited longer than its client's message
   lifetime becomes `expired`, and the client is told.
2. **Status callbacks:** a callback or `dlr-url` that did not answer 2xx is tried again,
   up to 10 times over a few hours.
3. **Clean-up (privacy):** message text past each client's chosen days, messages older than
   `retention_days` (default 90), expired
   pairing codes and failed sign-ins older than 24 hours are deleted.

Without the cron, 1 and 2 still run whenever a phone polls (every 5 seconds) or the admin
page is opened, so a server with a phone online works almost the same. But while no phone
is online, messages do not expire on time and failed callbacks are not retried; and the
clean-up (3) **never** runs, so message records are kept for ever instead of
`retention_days`.

### First visit

Open `/admin` over HTTPS (the tables are created on first use; plain HTTP is redirected).
The page asks for the **installation code**: the server has just written it to
`var/setup.code`, beside `config.php` (option A: `/home/ACCOUNT/lmg-smsbridge/server/var/`;
option B: `/home/ACCOUNT/lmg-smsbridge/var/`). Open the file in cPanel's File Manager and type
the code — only someone with access to the server's files can set the admin password. Then
**Generate the admin password**: the server creates it and shows it once; copy it to your password manager
and click **I have copied the password**. The code file is then deleted. Then:

- **Clients → Create client** (e.g. `myapp`). The password is shown once.
  **Edit** sets its usage limits.
- **Phones → Pair a phone**. It shows a code valid for 15 minutes.
- **Send a test** once the phone is on.

The **Integration guide** (`/docs`) explains to developers of other applications how to send
messages and get their results, with examples.

## Phone

1. Build: `android/build-apk.sh`. That gives `android/dist/lmg-smsbridge-<version>.apk`
   (needs `openjdk@17` and `android-commandlinetools` from Homebrew).
2. Copy the APK to the phone and install it. Android asks you to allow installing
   from that source.
3. Open the app. Enter the server address (with `https://`; the app uses HTTPS even if
   `http://` is typed, except for a server on the local network), the pairing code and a name, then tap
   **Pair** and **Start the gateway**. Allow SMS and notifications, and turn off
   battery optimization. The phone's name can be changed later in the app (**Save name**).
4. Leave the phone on the charger and on Wi-Fi. On a dual-SIM phone, messages go out
   through the SIM chosen for SMS in Android's settings.

From 1.3.0 the app has a new Android package (`com.lmgsystems.smsbridge`): it installs next to
an app 1.2.0 or older instead of updating it. Pair the new one, start its gateway, then
uninstall the old app and remove the old phone on the dashboard.

## ESP32 board (instead of a phone)

A LilyGO T-Call A7670E (V1.0) board — an ESP32 and a 4G modem — does the same job as the
phone, powered by USB, with no screen and no operating system to look after.

1. **Flash** the firmware: from the browser (`firmware/esp32/flasher/`, Chrome or Edge, with
   the image and `manifest-tcall_a7670.json` of a release beside it), or with esptool:
   `esptool --chip esp32 write-flash 0x0 lmg-smsbridge-esp32-tcall_a7670-<version>.bin`.
   To build it yourself: `pio run -e tcall_a7670` in `firmware/esp32/` (PlatformIO).
2. The board opens its own Wi-Fi network, `LMG-smsBridge-XXXX`; its password is printed at the
   end of flashing and on the serial console. Join it and open `http://192.168.4.1/`.
3. Add a Wi-Fi network, and on the **Server** tab enter the server address and a pairing
   code. Mobile data through the board's own SIM can be turned on in the **Phone** tab
   (off by default; Wi-Fi first unless you choose otherwise).

Details, including the acceptance tests, in `docs/esp32-firmware.md`.

## Admin password

There is one admin password and no username, always generated by the server.
**Admin password → Generate a new password** creates a new one; the old one stays in use
until you click **I have copied the password**, and then every other signed-in browser is
signed out. Lost it? In phpMyAdmin run
`DELETE FROM settings WHERE name = 'admin_password_hash';` — the next visit to `/admin`
writes a new installation code to `var/setup.code` and asks for it, as on the first visit.

## Using it from an application

Applications that support a Kannel or "generic HTTP SMS gateway" need three settings:

| Setting | Value |
|---|---|
| URL | `https://sms.example.pt/cgi-bin/sendsms` (in a folder: `https://example.pt/lmg-smsbridge/cgi-bin/sendsms`) |
| username | the client's username, e.g. `myapp` |
| password | the client's password |

For everything else — the JSON API, delivery reports and code examples — see the
**Integration guide** at `/docs` on your server, or `docs/protocol.md`.

## Limits and caveats

- **Usage limits:** each client and each phone has its own limits, edited in the admin
  page (SMS per 1 hour / 1 day / 7 days / 30 days — counted in parts, so a 3-part
  message counts as 3 — minimum gap, sending window, and for clients a message
  lifetime). Over a limit, messages stay queued. New phones
  start at 200 a day with a 10-second gap (`daily_cap`, `min_interval_seconds`).
  Tariffs with free or unlimited SMS usually forbid automated sending: keep the
  volume low and check the SIM's terms.
- **Several phones:** each phone can serve all clients or only some, and each client can use
  any phone or only some (edited on either page). Phones can be *main* or *backup* (a backup
  only sends what waited its delay), and the dashboard sets the distribution: *first come*, or
  *balanced* by SMS sent in 24 hours and each phone's weight. See `docs/protocol.md` §3.
- **Lockout:** 5 failed sign-ins from one address in 15 minutes lock that address for
  15 minutes (admin, client API, pairing and phone tokens counted separately). The
  dashboard lists locked addresses with an **Unlock** button. See `docs/protocol.md` §4.
- **Phone identity:** the app identifies the phone by its Android ID (Android does not
  give ordinary apps the IMEI). Pairing the same phone again keeps its alias and limits.
- **Sender:** the recipient sees the SIM's number. The `from` parameter is only stored.
- **What a client may queue:** at most 100 numbers per request (`max_recipients`) and 1000
  messages waiting per client (`max_queued_per_client`); over that, the request gets 429 and
  nothing is queued.
- **Sharing a phone between clients:** replies are linked to the client that last wrote to that
  number through that phone. If two clients sharing a phone wrote to the same person in the last
  7 days, the reply stays unassigned (the Inbox shows the possible clients) and a `STOP` opts out
  of all of them. When clients must be kept apart, give each its own phone (each phone's
  **Clients**, or each client's **Phones**).
- **Kannel with `GET`:** the password goes in the URL and web server logs keep it. Prefer `POST`
  or HTTP Basic; the client's page warns when it was used.
- **Duplicates:** a phone that took a message and went silent (no report within 120 s) leaves it
  `uncertain` for 10 minutes, waiting for that phone's report. Then each client's choice
  (**Phone silent after taking a message** on its page): send it again (the default; it may arrive
  twice) or fail it (it may be lost). JSON clients can send an `Idempotency-Key` header so that
  retrying a request never queues it twice.
- **Monitoring:** the dashboard shows **Needs attention** when the cron has stopped, no phone is
  online, a message has waited over 15 minutes or the encryption key does not match the stored
  text. `GET /health` answers 200 or 503 with the same checks, for an uptime monitor.
- **Privacy:** message text (sent and received) is stored encrypted with a key kept in
  its own file (`var/text.key`, created by the server; back it up with the database, or
  the text cannot be read — the dashboard says so if the two do not match). Each client chooses on its page how many days its text is
  kept (90 by default, `text_days`; empty = for ever, 0 = erased once final); message rows
  go after `retention_days` (90), never before their text.

## Backups and restore

Back up **the database and `var/text.key` together**: one without the other leaves the message
text unreadable. To test a restore, put both on a copy of the server (another folder or a local
install with the same `config.php`), open `/admin`, and check that **Needs attention** does not
report the key and that recent messages show their text in the history.

## Tests

`php server/tests/run.php` runs the whole flow (Kannel, JSON, pairing, leases,
limits, callbacks, admin) against SQLite and PHP's built-in server.

## License

LMG-smsBridge is © 2026 [LMG-Systems](https://lmg-systems.com) and is released under the
[MIT License](LICENSE).

The ESP32 firmware is built with the Arduino core for the ESP32 and ArduinoJson, and the
Android build uses the Gradle wrapper; each keeps its own license.
