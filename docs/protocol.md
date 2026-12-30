# lmg-smsbridge — protocols

lmg-smsbridge turns an Android phone with a SIM card into an SMS gateway, with no
third-party service in the path:

```
client application ──HTTP──▶ bridge server (PHP + MariaDB) ◀──polls── Android app ──SMS──▶ recipient
```

The server only queues messages. The phone asks for the next message, sends it
through its SIM and reports the result. The server never connects to the phone,
so the phone can sit behind any NAT or mobile network.

## 1. Client interface — Kannel compatible

The de facto standard HTTP interface of SMS gateways (Kannel `sendsms`). Clients
that support "Kannel" or a "generic HTTP gateway" work unchanged.

`GET` or `POST` (form) `/cgi-bin/sendsms`

| Parameter | |
|---|---|
| `username`, `password` | client credentials (`user`, `pass` also accepted). Instead, HTTP Basic with the same credentials (then leave both out). With `GET` the password goes in the URL, where web server and proxy logs may keep it: the client's page then shows a warning |
| `to` | receiver(s), international format (`+351912345678` or `00351…`); several separated by spaces, at most `max_recipients` (100) per request. Without `+` or `00` the server's `default_country_code` is added (if set). A length that does not fit the country code is refused (e.g. `+912345678`: +91 needs 10 digits) |
| `text` | message text, UTF-8 |
| `from` | sender — stored for reference only: the phone always sends from its own number |
| `dlr-url` | optional delivery report URL (see below) |
| `dlr-mask` | optional bit mask of the reports wanted: 1 delivered, 2 not delivered, 8 sent, 16 failed/rejected |

Responses (plain text, as Kannel):

| HTTP | Body |
|---|---|
| 202 | `0: Accepted for delivery` (the header `X-Message-Id` carries the message id; several ids are comma separated) |
| 400 | `Missing receiver number` / `Missing text` / `Invalid receiver number…` (followed by the reason) / `Text too long` / `Too many receivers…` |
| 403 | `Authorization failed for sendsms` |
| 429 | `Too many messages waiting…`: the client already has `max_queued_per_client` (1000) messages queued; nothing was queued, try again after `Retry-After` |

**Delivery reports.** For each event whose bit is in `dlr-mask`, the server calls
`dlr-url` with `GET`, after replacing:

| Escape | Value |
|---|---|
| `%d` | report type: 1 delivered, 2 not delivered, 8 sent, 16 failed |
| `%p` | receiver |
| `%P` | sender (`from`) |
| `%t` | time `YYYY-MM-DD HH:MM:SS` |
| `%T` | Unix time |
| `%A` | reply text (`OK` or the error) |
| `%I`, `%i` | message id |
| `%%` | `%` |

A report is retried with growing delays (up to 10 times) until the URL answers 2xx.

## 2. Client interface — JSON

HTTP Basic authentication with the same client credentials.

`POST /api/v1/messages`

```json
{"to": "+351912345678", "text": "Código: 123456", "from": "MyApp",
 "callback_url": "https://example.com/sms-status?token=…"}
```

`to` may also be a list (at most `max_recipients`, 100). Answer `202`:

```json
{"messages": [{"id": "9f2c…", "to": "+351912345678", "status": "queued"}]}
```

`GET /api/v1/messages/{id}` → `{"id", "to", "status", "error", "created_at", "sent_at", "delivered_at"}`
(times in ISO 8601).

Errors: `400` `{"error": "…"}` (invalid number, missing or too long text, too many receivers), `401`,
`429` `{"error": "Too many messages waiting…", "retry_after": 60}` when the client already has
`max_queued_per_client` (1000) messages queued — nothing of that request is queued.

When `callback_url` is given, every status change is `POST`ed there as JSON:
`{"id", "to", "status", "error", "at"}`.

**Statuses:** `queued` → `leased` (taken by a phone) → `sent` → `delivered` | `undelivered`;
or `failed` (the phone could not send, or never reported back) or `expired`
(no phone took it in time). `uncertain`: the phone took it and went silent, so it may have
been sent (see §3); no callback is made for it, only for what it becomes.

**Idempotency-Key.** A header `Idempotency-Key: <1–64 visible ASCII characters>` on
`POST /api/v1/messages` makes the request safe to send again (after a timeout, say): the same key
with the same body within 24 hours returns the first answer (`202`, same ids, header
`Idempotent-Replayed: true`) and queues nothing; the same key with another body → `409`. Keys are
per client. The Kannel interface has no such header.

**Opt-out.** A number that sent `STOP` (or another `optout_keywords` word) to a client is refused for
that client: `400` `{"error": "Recipient opted out: …", "opted_out": ["+351…"]}` (Kannel: `400` with
the same text). Nothing of the request is queued. `START` (`optin_keywords`) undoes it.
Messages of that client still queued for the number when the `STOP` arrives become `failed`
with the error `recipient opted out (sent STOP); not sent` (the callback or `dlr-url` is called);
one a phone already holds still goes.

### Incoming messages (replies)

Replies to a client's messages reach it in the ways the administrator sets on the client's page
(several may be on). Each item:

```json
{"type": "reply", "id": "c1d0…", "seq": 812, "from": "+351912345678", "text": "OK, thanks",
 "received_at": "2026-11-29T10:15:02+00:00", "parts": 1, "in_reply_to": "9f2c…"}
```

`type` is `reply`, `opt_out` (the person sent STOP) or `opt_in` (START). `in_reply_to` is the id of
the message it answers, as returned when it was queued. `text` is `null` once erased.

**A phone shared by several clients.** A reply is linked to the last message that phone sent to the
number. When, within `inbound_link_days`, that phone sent to the number for more than one client,
the reply cannot be told apart: it stays **unassigned** (the Inbox names the possible clients and the
administrator can assign it), a `STOP` puts the number on the opt-out list of **every** one of them
(none is told by webhook; each sees it in its opt-out list), and a `START` changes nothing. Phones
dedicated to one client each never meet this.

- **Webhook:** `POST` of the item as JSON. Headers `X-Smsbridge-Timestamp` (Unix time) and, when
  the client has a webhook secret, `X-Smsbridge-Signature: sha256=<hex HMAC-SHA256 of
  "<timestamp>.<body>" with the secret>`. Answer any 2xx; otherwise it is retried after 1, 5, 15 and
  60 minutes, then every 6 hours, for up to 3 days.
- **Kannel style:** `GET` on the client's URL with `%p` sender, `%b` text, `%a` text with single
  spaces, `%k` first word, `%t` time (`Y-m-d H:i:s`), `%T` Unix time, `%I` id, `%y` type; same retries.
  With both a webhook and a Kannel URL, a retry calls both again: use `id` to drop duplicates.
- **Pull:** `GET /api/v1/inbound?after=<seq>&limit=<1–100>` (HTTP Basic) →
  `{"messages": [...], "next_after": 815}`, oldest first; then `POST /api/v1/inbound/ack`
  `{"ids": ["c1d0…"]}` → `{"acknowledged": 1}`.

Callbacks, webhooks and Kannel-style URLs are never called on private or reserved addresses
(127.0.0.1, 10.x, 192.168.x…) unless `allow_private_callbacks` is on.

## 3. Device interface (the Android app)

Bearer token in `Authorization`. All bodies are JSON.

**Pairing.** The administrator creates a one-time pairing code (valid 15 minutes)
in the admin page. The app sends:

`POST /device/v1/pair` `{"code": "K7Q2-9XMB", "name": "Samsung A14", "device_key": "3f2a9c1e7b4d8a60", "app_version": "0.2.0"}`
→ `{"device_id": 3, "token": "…", "name": "Samsung A14", "alias": ""}` (the token is shown only once).

`device_key` identifies the phone: a phone that pairs again with the same key keeps its
record (alias, limits, history) and gets a new token; the old one stops working. The app
uses the Android ID, because Android 10 and later do not let ordinary apps read the IMEI.
The Android ID survives reinstalls and updates, and changes only on a factory reset.

**Name.** `POST /device/v1/hello` `{"name": "Office phone", "device_key": "…", "app_version": "0.2.0", "paused": false}`
→ `{"device_id": 3, "name": "Office phone", "alias": "Desk", "server_version": "1.0.0", "clients": [{"name": "My app", "username": "myapp"}], "inbound": true}`.
The app sends it when it starts and when the user changes the phone's name, and also to keep in touch
while it takes no messages: with no mobile network, or paused by the user (`"paused": true`, every
minute; the admin page then shows the phone as paused). `paused` is optional: left out, the server
keeps what it had; asking for messages (`next`) clears it. `clients` are the active clients whose
messages this phone may send (both sides allow it), for the app's settings. The administrator may set an alias
on the server, which is shown instead of the phone's own name.

**Next message.** `POST /device/v1/next`
`{"app_version": "1.0.0", "info": "battery 87%, charging", "network": {"operator": "Carrier", "type": "LTE", "signal": 3}}`

`network` is optional: the operator's name, the network type (`2G`, `3G`, `LTE`, `5G`) and the
signal level from 0 to 4, as Android reports them for the SIM used for SMS. The ESP32 board also
sends `"dbm"` (mobile signal, RSSI in dBm), `"wifi_dbm"` (its Wi-Fi signal) and `"wifi_ip"` (its
address on that network), all optional. The admin page shows signal bars (and for the board a Wi-Fi
fan with its address), with the dBm values as tooltips.

```json
{"message": {"id": "9f2c…", "to": "+351912345678", "text": "Código: 123456", "client": "myapp"},
 "retry_after": 0,
 "phone": {"limit_hour": 0, "used_hour": 3, "limit_day": 200, "used_day": 12, "limit_week": 0, "used_week": 40,
           "limit_month": 0, "used_month": 150, "min_interval": 10, "window": ""},
 "server_version": "1.0.0"}
```

or `{"message": null, "retry_after": 5, "phone": {…}, "server_version": "1.0.0"}`; both also carry `clients`, as `hello` does. The app waits `retry_after` seconds
before asking again; with a message, it sends it and asks again at once. `client` is the username of
the message's client (`admin` for one sent from the admin page). `phone` carries this phone's limits
(0 = no limit), the SMS parts it used in each window and its sending window, for the app's own display.

**Usage limits.** Each client and each phone has, set in the admin page:

| Limit | |
|---|---|
| SMS in 1 hour, 1 day, 7 days, 30 days | rolling windows, counted in SMS parts; 0 = no limit |
| minimum gap | seconds between two messages; 0 = none |
| sending window | `HH:MM`–`HH:MM` in the server's time zone (may cross midnight); empty = any time |
| message lifetime (clients only) | a message queued longer than this expires; 0 = never |

What counts are the SMS parts of the messages handed to a phone, sent or delivered: a
message split in 3 parts counts as 3, as the operator counts it (failures do not count).
The parts are the server's estimate (GSM 7-bit: 160, or 153 per part; Unicode: 70, or 67
per part). A message with more parts than a limit allows goes as soon as nothing else is
counted in that window, so it is never stuck. When a client is over a limit its messages stay queued, and other clients'
messages go first. When a phone is over a limit it gets no message and is told to ask
again within 60 seconds, so that a raised limit takes effect soon. New phones start with
`daily_cap` and `min_interval_seconds` from the configuration; new clients with
`message_ttl_seconds`. Phone limits protect the SIM from the operator's fair-use rules.

**Several phones.** Every phone asks for work on its own; which one gets a message is decided
when it asks:

- **Assignment.** A phone may serve *all clients* (the default) or *only* the clients ticked on
  its page; a client may use *any phone* (the default) or *only* the phones ticked on its page.
  Both pages edit the same links. A message of client C goes to phone P only if both allow it;
  the dashboard flags a client that no active phone can serve.
- **Role.** A *main* phone takes messages at once; a *backup* phone only takes messages that
  have waited its backup delay (default 60 s) — for when the main phones are off or at their limits.
- **Distribution** (one setting for the whole server, on the dashboard): *first come* — the phone
  that asks first sends; *balanced* — among the main (or among the backup) phones that are
  online, allowed and within their limits, the message goes to the one with the fewest SMS in
  the last 24 hours divided by its *weight* (default 1; weight 2 sends twice as much). A phone
  that should give way gets no message and asks again 2 seconds later; a message that has waited
  more than 20 seconds goes to whichever phone asks, so it is never held back for long.

**A phone asks for a message only after reporting the one it had** (the app keeps unsent reports
and sends them first). So when a phone asks for a message while one is still leased to it, the
answer that carried it was lost: it goes back to the queue, and that does not count as an attempt.

A message is leased to the phone for `lease_seconds` (default 120). If no report arrives in time,
the phone may have sent it and lost its connection: the message becomes `uncertain`, stays with
that phone and is offered to no other for `uncertain_seconds` (default 600). A late report from
the phone settles it; the phone asking for a message instead returns it to the queue (above).
If the phone stays silent, the client's choice on its page applies: **send it again** (default; a
duplicate is possible) — back to the queue, up to `max_attempts` (default 3), then `failed` — or
**do not send it again**: `failed` with the error `the phone took it and went silent; …`.

**Report.** `POST /device/v1/messages/{id}/status`
`{"status": "sent" | "failed" | "delivered" | "undelivered" | "uncertain", "error": "…"}` → `{"ok": true}`.
Repeating a report is harmless. `sent`/`failed` close the lease; `delivered` and
`undelivered` follow later, when the operator's delivery report reaches the phone.
`uncertain` is for a message the device started sending and cannot tell whether it went out
(the app was killed or the device restarted mid-send): the device notes the message id before
sending and, if it finds that note on start, reports `uncertain` before asking for work. The
message then waits `uncertain_seconds` and the client's choice applies, as for a lease that ran
out; asking for a message does not return it to the queue. A server older than this answers 400:
drop the report.

**Incoming SMS.** `POST /device/v1/inbound`

```json
{"messages": [{"id": "5b1f…", "from": "912345678", "from_e164": "+351912345678",
  "text": "OK, thanks", "received_at": 1764410102, "parts": 1, "sim": 1}]}
```

→ `{"accepted": ["5b1f…"], "inbound": true}`. Up to 50 per call. `id` is made by the phone from
sender, operator timestamp and text, so a message caught both as it arrived and later in the inbox
has one id; ids already known are accepted again. `from` is the sender as received; `from_e164` is
the international form the phone worked out with its network's country (empty when unknown); the
server uses it, else `default_country_code`. More than `inbound_per_minute` (default 120) per phone
→ `429` with `retry_after`; the phone keeps the rest. `hello` and `next` answers carry `"inbound"`:
`false` when the administrator switched forwarding off for the phone (what it forwards is then dropped).

The server links a message from a number to the client of the last message sent to that number by
that phone in `inbound_link_days` (default 7) and that really went out (`sent`, `delivered`,
`undelivered`). Otherwise it is **unassigned** (Inbox, deleted after `inbound_unassigned_days`).
Named and short senders (the operator, banks) are the phone's **SIM messages** (last 20 per phone).

## Monitoring

`GET /health` (no sign-in) → `200 {"ok": true, "checks": {"cron": true, "phones": true, "queue": true,
"key": true}}`, or `503` with `false` on what needs the administrator: the cron has not run for
`alert_cron_minutes` (5), no phone is online and taking messages, a message of an active client has
been queued for over `alert_queue_minutes` (15), or the encryption key is not the one the stored text
was written with. Only true/false is shown; the dashboard shows the details under **Needs
attention**. Point an uptime monitor at it.

## 4. Access and lockout

| Who | Credentials |
|---|---|
| administrator | one password, generated by the server (first visit to `/admin`, or Admin password → Generate a new password; it takes effect when confirmed as copied), then a session cookie; forms carry a CSRF token |
| clients | username and password (Kannel parameters, or HTTP Basic on the JSON API) |
| phones | one-time pairing code, then a bearer token; only hashes are stored |

**Lockout.** After `lockout_failures` failed sign-ins (default 5) from one IP address within
`lockout_window` seconds (default 900), that address is refused for `lockout_seconds`
(default 900) after the last failure, even with the right credentials. Each kind of access
is counted and locked separately: admin sign-in, client API, phone pairing, phone token.
Locked requests get HTTP **429** with `Retry-After` (plain text on the Kannel interface,
JSON elsewhere). The admin page lists locked addresses and can unlock them.

A **suspended** phone gets **403** `{"error": "phone suspended", "retry_after": 60}`: it keeps
its pairing and asks again later; this does not count as a failed sign-in. Only an unknown
token gets 401, after which the app forgets its pairing.

**HTTPS only.** Passwords, tokens and message text travel in every request, so over plain
HTTP the server refuses the client API, the Kannel interface, the phone API and the admin
sign-in with **403** `HTTPS required…` (a redirect would let the client send them in clear on
every call); pages opened with `GET` are redirected to `https://`. `require_https => false`
turns this off for tests on a local network; behind a proxy that ends HTTPS and forwards plain
HTTP (e.g. Cloudflare), `trust_forwarded_proto => true` accepts its `X-Forwarded-Proto: https`.
The app connects with `https://` even when `http://` is typed, except to a server on the local
network (private IP, `localhost`, `*.local`). Prefer `POST` on the Kannel interface, so that the
password does not appear in web server logs.

## 5. Privacy

Message text, sent and received, is stored **encrypted** (libsodium secretbox, stored as
`enc1:` + base64 of nonce and ciphertext). The key is not in the database: it is `text_key` in
the configuration, or else a key file the server creates once (`var/text.key`, chmod 600;
`text_key_file` to put it elsewhere). A copy of the database alone shows no text; losing the
key file makes the stored text unreadable.

Each client chooses on its own page how many days its text is kept (`text_days` on the client,
no upper limit; new clients start with `text_days` from the configuration, default 90; empty on
the page = for ever, stored as `-1`; `0` = erased as soon as a message is final). Messages sent
from the admin page use the configuration's value. `keep_text` = true keeps all text until the
row is deleted. Rows are deleted after `retention_days` (default 90), but never before their
text: a client that keeps text for ever keeps its rows for ever.

**Conversations.** The admin and the client can write from a conversation. The message is the
client's (or the admin's, in a conversation without client), with its limits and opt-out, and is
sent through the phone the person last wrote to (`pin_device_id`), so it comes from the number
they know; any phone when that one is suspended or unknown. Unassigned incoming messages are deleted after `inbound_unassigned_days`
(default 7).
Opt-out lists last as long as the client; a number removed from one is deleted.
