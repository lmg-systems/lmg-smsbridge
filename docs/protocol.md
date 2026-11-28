# lg-smsbridge — protocols

lg-smsbridge turns an Android phone with a SIM card into an SMS gateway, with no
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
| `username`, `password` | client credentials (`user`, `pass` also accepted) |
| `to` | receiver(s), international format (`+351912345678` or `00351…`); several separated by spaces. Without `+` or `00` the server's `default_country_code` is added (if set). A length that does not fit the country code is refused (e.g. `+912345678`: +91 needs 10 digits) |
| `text` | message text, UTF-8 |
| `from` | sender — stored for reference only: the phone always sends from its own number |
| `dlr-url` | optional delivery report URL (see below) |
| `dlr-mask` | optional bit mask of the reports wanted: 1 delivered, 2 not delivered, 8 sent, 16 failed/rejected |

Responses (plain text, as Kannel):

| HTTP | Body |
|---|---|
| 202 | `0: Accepted for delivery` (the header `X-Message-Id` carries the message id; several ids are comma separated) |
| 400 | `Missing receiver number` / `Missing text` / `Invalid receiver number…` (followed by the reason) / `Text too long` |
| 403 | `Authorization failed for sendsms` |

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

`to` may also be a list. Answer `202`:

```json
{"messages": [{"id": "9f2c…", "to": "+351912345678", "status": "queued"}]}
```

`GET /api/v1/messages/{id}` → `{"id", "to", "status", "error", "created_at", "sent_at", "delivered_at"}`
(times in ISO 8601).

When `callback_url` is given, every status change is `POST`ed there as JSON:
`{"id", "to", "status", "error", "at"}`.

**Statuses:** `queued` → `leased` (taken by a phone) → `sent` → `delivered` | `undelivered`;
or `failed` (the phone could not send, or never reported back) or `expired`
(no phone took it in time).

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
→ `{"device_id": 3, "name": "Office phone", "alias": "Desk", "server_version": "1.0.0", "clients": [{"name": "My app", "username": "myapp"}]}`.
The app sends it when it starts and when the user changes the phone's name, and also to keep in touch
while it takes no messages: with no mobile network, or paused by the user (`"paused": true`, every
minute; the admin page then shows the phone as paused). `paused` is optional: left out, the server
keeps what it had; asking for messages (`next`) clears it. `clients` are the active clients whose
messages this phone may send (both sides allow it), for the app's settings. The administrator may set an alias
on the server, which is shown instead of the phone's own name.

**Next message.** `POST /device/v1/next`
`{"app_version": "1.0.0", "info": "battery 87%, charging", "network": {"operator": "Carrier", "type": "LTE", "signal": 3}}`

`network` is optional: the operator's name, the network type (`2G`, `3G`, `LTE`, `5G`) and the
signal level from 0 to 4, as Android reports them for the SIM used for SMS. The admin page shows them.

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

A message is leased to the phone for `lease_seconds` (default 120). If no report
arrives in time it goes back to the queue, up to `max_attempts` (default 3); then
it fails. A phone that sent but could not report may therefore send a duplicate.

**Report.** `POST /device/v1/messages/{id}/status`
`{"status": "sent" | "failed" | "delivered" | "undelivered", "error": "…"}` → `{"ok": true}`.
Repeating a report is harmless. `sent`/`failed` close the lease; `delivered` and
`undelivered` follow later, when the operator's delivery report reaches the phone.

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

Use HTTPS in production: passwords and tokens travel in every request. Prefer `POST` on
the Kannel interface, so that the password does not appear in web server logs.

## 5. Privacy

The message text is erased as soon as the message reaches a final state (sent,
failed, expired), unless `keep_text` is on. Message metadata is deleted after
`retention_days` (default 30).
