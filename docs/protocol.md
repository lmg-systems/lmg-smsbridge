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
| `to` | receiver(s), international format (`+351912345678` or `00351…`); several separated by spaces |
| `text` | message text, UTF-8 |
| `from` | sender — stored for reference only: the phone always sends from its own number |
| `dlr-url` | optional delivery report URL (see below) |
| `dlr-mask` | optional bit mask of the reports wanted: 1 delivered, 2 not delivered, 8 sent, 16 failed/rejected |

Responses (plain text, as Kannel):

| HTTP | Body |
|---|---|
| 202 | `0: Accepted for delivery` (the header `X-Message-Id` carries the message id; several ids are comma separated) |
| 400 | `Missing receiver number` / `Missing text` / `Invalid receiver number` / `Text too long` |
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

`POST /device/v1/pair` `{"code": "K7Q2-9XMB", "name": "Samsung A14", "app_version": "0.1.0"}`
→ `{"device_id": 3, "token": "…"}` (the token is shown only once).

**Next message.** `POST /device/v1/next` `{"app_version": "0.1.0", "info": "battery 87%, charging"}`

```json
{"message": {"id": "9f2c…", "to": "+351912345678", "text": "Código: 123456"}, "retry_after": 0}
```

or `{"message": null, "retry_after": 5}`. The app waits `retry_after` seconds
before asking again; with a message, it sends it and asks again at once. The
server uses `retry_after` to enforce the sending limits (minimum interval between
messages and daily cap per phone), protecting the SIM from the operator's
fair-use rules.

A message is leased to the phone for `lease_seconds` (default 120). If no report
arrives in time it goes back to the queue, up to `max_attempts` (default 3); then
it fails. A phone that sent but could not report may therefore send a duplicate.

**Report.** `POST /device/v1/messages/{id}/status`
`{"status": "sent" | "failed" | "delivered" | "undelivered", "error": "…"}` → `{"ok": true}`.
Repeating a report is harmless. `sent`/`failed` close the lease; `delivered` and
`undelivered` follow later, when the operator's delivery report reaches the phone.

## 4. Privacy

The message text is erased as soon as the message reaches a final state (sent,
failed, expired), unless `keep_text` is on. Message metadata is deleted after
`retention_days` (default 30).
