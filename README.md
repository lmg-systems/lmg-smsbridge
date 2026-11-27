# lg-smsbridge

An SMS gateway that sends through an Android phone's own SIM card, with no
third-party service in the path. Any client that talks to a Kannel-style HTTP gateway can use it.

```
client ──HTTP (Kannel sendsms or JSON)──▶ server (PHP + MariaDB) ◀──polls── Android app ──SMS──▶ recipient
```

- `server/` — PHP 8.1+ with MariaDB/MySQL (or SQLite for tests). Queue, client API, phone API, admin page.
- `android/` — the phone app (Kotlin, Android 8+).
- `docs/protocol.md` — the three interfaces: Kannel, JSON and the phone's.

## Server on cPanel

1. **Subdomain** (e.g. `sms.example.pt`) with AutoSSL. Upload the `server/` folder to
   `/home/ACCOUNT/lg-smsbridge/server` and point the subdomain's document root to
   `/home/ACCOUNT/lg-smsbridge/server/public`. Only `public/` is reachable from the web.
2. **Database:** *MySQL Databases* → create a database and a user with all privileges on it.
3. **Configuration:** copy `server/config.example.php` to `server/config.php` and fill in
   the database and `admin_password_hash` (on the Mac: `php server/bin/hash-password.php`).
   The secrets also go to the vault, never to git.
4. **Cron** (*Cron Jobs*, every minute):
   `* * * * * php /home/ACCOUNT/lg-smsbridge/server/bin/cron.php`
5. Open `https://sms.example.pt/admin`, sign in (the tables are created on first use) and:
   - **Clients → Create client** (e.g. `myapp`). The password is shown once.
     **Edit** sets its usage limits.
   - **Phones → Pair a phone**. It shows a code valid for 15 minutes.
   - **Send a test** once the phone is on.

## Phone

1. Build: `android/build-apk.sh`. That gives `android/dist/lg-smsbridge-<version>.apk`
   (needs `openjdk@17` and `android-commandlinetools` from Homebrew).
2. Copy the APK to the phone and install it. Android asks you to allow installing
   from that source.
3. Open the app. Enter the server address, the pairing code and a name, then tap
   **Pair** and **Start the gateway**. Allow SMS and notifications, and turn off
   battery optimization. The phone's name can be changed later in the app (**Save name**).
4. Leave the phone on the charger and on Wi-Fi. On a dual-SIM phone, messages go out
   through the SIM chosen for SMS in Android's settings.

## Using it from an application

Applications that support a Kannel or "generic HTTP SMS gateway" need the URL
`https://sms.example.pt/cgi-bin/sendsms`, a username (e.g. `myapp`) and the client's password.

## Limits and caveats

- **Usage limits:** each client and each phone has its own limits, edited in the admin
  page (SMS per 1 hour / 1 day / 7 days / 30 days — counted in parts, so a 3-part
  message counts as 3 — minimum gap, sending window, and for clients a message
  lifetime). Over a limit, messages stay queued. New phones
  start at 200 a day with a 10-second gap (`daily_cap`, `min_interval_seconds`).
  Tariffs with free or unlimited SMS usually forbid automated sending: keep the
  volume low and check the SIM's terms.
- **Lockout:** 5 failed sign-ins from one address in 15 minutes lock that address for
  15 minutes (admin, client API, pairing and phone tokens counted separately). The
  dashboard lists locked addresses with an **Unlock** button. See `docs/protocol.md` §4.
- **Phone identity:** the app identifies the phone by its Android ID (Android does not
  give ordinary apps the IMEI). Pairing the same phone again keeps its alias and limits.
- **Sender:** the recipient sees the SIM's number. The `from` parameter is only stored.
- **Duplicates:** a phone that sends but cannot report before its lease ends
  (120 s) may send a message twice.
- **Privacy:** the text is erased when the message reaches a final state, and the
  rest after `retention_days`.

## Tests

`php server/tests/run.php` runs the whole flow (Kannel, JSON, pairing, leases,
limits, callbacks, admin) against SQLite and PHP's built-in server.
