# Proposal: receiving SMS (replies and other incoming messages)

Status: **phases 1–3 implemented** (server and Android app 1.1.0): capture, inbox, linking, delivery
by webhook, Kannel-style URL and pull, opt-out and automatic reply, client and admin pages. Phase 4
(reply in the webhook response, e-mail) and phase 5 (ESP32) are still to do. Decisions taken:
STOP words in Portuguese and English; text kept 7 days after delivery; dual-SIM phones forward
only the sending SIM; e-mail by SMTP with `mail()` as fallback and operator messages to one
optional address (both phase 4).

Differences from the text below, found while building it:

- The phone sends `from_e164`, the number in international form worked out with its network's
  country (`PhoneNumberUtils`); the server uses it and falls back to `default_country_code`.
- The webhook signature covers `"<timestamp>.<body>"`, not only the body, so an old request cannot
  be replayed with a new timestamp.
- Opt-outs from a client's own page are read-only; the administrator removes numbers.
- The Inbox masks numbers in lists; the conversation view shows them in full.

## 1. The problem

lmg-smsbridge only sends. But a message sent from a SIM card comes from an ordinary phone
number, and people answer it: "OK", "Who is this?", "STOP", a question about the message.
Today those replies land in the gateway phone's own SMS app, where nobody reads them, and
the client application that sent the message never learns about them.

Other SMS arriving on the SIM go unnoticed too: the operator's credit and balance
warnings, notices that a plan is about to expire, promotions.

Goal: capture every SMS the SIM receives, link it to the client that is talking to that
number, and hand it to that client in the ways SMS gateways usually do.

## 2. What other gateways do

| Gateway | How incoming SMS reach the application | Replying | Extras |
|---|---|---|---|
| **Kannel** (smsbox) | `sms-service` groups match keywords; `get-url` / `post-url` calls an HTTP URL with placeholders: `%p` sender, `%P` receiver, `%a` text, `%t` time, `%i` SMSC id, `%k` keyword | The HTTP response body is sent back to the sender as an SMS (unless `omit-empty` / `max-messages = 0`) | Keyword routing to different services; a default service for anything unmatched; concatenated parts reassembled before delivery |
| **Twilio** | Webhook per number (or per messaging service): `POST` with `From`, `To`, `Body`, `MessageSid`, `NumSegments` | The webhook's response (TwiML) may send a reply | STOP / START / HELP handled automatically (opt-out list per sender); signed requests (`X-Twilio-Signature`, HMAC); fallback URL if the webhook fails; message log with both directions |
| **Vonage** | Inbound webhook (`GET` or `POST`) with `msisdn` (sender), `to`, `text`, `messageId`, `keyword`, `message-timestamp`; long messages either reassembled or delivered per part (`concat-ref`, `concat-part`, `concat-total`) | Send a new message through the API | Signed webhooks; retries until the webhook answers 200 |
| **Infobip** | Forwarding to a URL per number or keyword, **or** pull: `GET /sms/1/inbox/reports` | Send through the API | Keyword-based routing; automatic replies; opt-out (STOP) management |
| **D7 Networks** | Two-way messaging on virtual numbers, delivered by webhook (details to confirm on an account) | Send through the API | — |

What they have in common:

1. Incoming messages are delivered by **webhook** (push), sometimes also by **pull** (an inbox API).
2. Delivery is **retried** until the receiver answers 200; a fallback URL is common.
3. Requests are **signed** so the receiver can trust them.
4. Long messages are **reassembled** before delivery.
5. **Opt-out keywords** (STOP) are handled by the gateway itself, per sender.
6. The webhook's **response may carry a reply** (Kannel, Twilio).
7. Conversations show **both directions** together.

## 3. Proposal

### 3.1 Capture on the device

**Android app**

- New permission `RECEIVE_SMS` (runtime permission). The app listens to
  `Telephony.Sms.Intents.SMS_RECEIVED_ACTION`; it does **not** need to be the default SMS
  app (only `SMS_DELIVER` requires that), so the phone's own SMS app keeps working and
  keeps its copy.
- Parts of a long message are joined (`Telephony.Sms.Intents.getMessagesFromIntent`, same
  sender, in order).
- Dual-SIM phones: the receiving subscription is recorded; only messages on the SIM used
  for sending are forwarded (setting: "this SIM only" / "all SIMs").
- Store and forward: each message gets a local id (UUID) and is kept in a small local queue
  until the server confirms it, so nothing is lost without network; the server ignores a
  repeated id.
- A switch in the app, "Forward incoming SMS to the server" (default on once the permission
  is granted), and a counter of messages forwarded / waiting.
- **Messages missed while the phone was locked.** After a reboot the app cannot run until the
  phone is unlocked for the first time (its storage is encrypted with the user's
  credentials); `SMS_RECEIVED` broadcasts sent in that time are not delivered later. The
  phone's SMS app still stores those messages, so when the gateway starts (after boot and on
  every start of the service) it sweeps the inbox (`Telephony.Sms.Inbox`, needs `READ_SMS`)
  for messages received since the last one it forwarded, and queues them as usual. The same
  sweep covers a crash or a forced stop of the app. Duplicates are avoided by keeping the
  last forwarded inbox id and the device-side UUID.
- **Paused gateway.** Pausing sending in the app does not stop forwarding: replies keep
  arriving while no messages go out. Stopping the gateway ("Stop the gateway and quit")
  stops both; the sweep catches up when it starts again.
- Note: Google Play restricts `RECEIVE_SMS` to default SMS apps and a few exceptions. The
  app is installed from its APK, so this does not apply; it matters only if it is ever
  published on Play.

**ESP32 firmware** (see `esp32-firmware.md`)

- `AT+CNMI=2,1` so the modem announces new messages with `+CMTI: "SM",<index>`; then
  `AT+CMGR=<index>` to read and `AT+CMGD=<index>` to delete once the server confirms.
- PDU mode (`AT+CMGF=0`) to read the concatenation header (UDH) of long messages and join
  the parts; parts wait in memory up to 10 minutes for the rest.
- Same local queue idea: messages stay on the SIM until confirmed (the SIM holds few, so
  confirm fast and delete).

### 3.2 Device interface

`POST /device/v1/inbound` (bearer token, as the other device calls)

```json
{"messages": [
  {"id": "c1d0…", "from": "+351912345678", "text": "OK, thanks",
   "received_at": 1764320000, "parts": 1, "sim": 1}
]}
```

→ `{"accepted": ["c1d0…"]}` — ids already known are accepted again (harmless). Up to 50
messages per call.

`from` is sent exactly as the phone received it. Operators may give it in national form
(`912345678`), international form (`+351912345678`) or as an alphanumeric name
(`MyBank`); the server normalises it (§3.3) and keeps the original as well. `hello` and `next` answers carry `"inbound": true|false`, so the server
can switch forwarding off for a phone.

### 3.3 Linking a message to a client

When a message arrives from number N on phone P:

0. **Normalise N** to the international form used for sent messages: a leading `00`
   becomes `+`; a national number gets the country code of the phone's network (as the
   phone reports it), or else `default_country_code`. Without this a reply in national form
   would never match the `+351…` the message was sent to. Short and alphanumeric senders are
   left as they are.
1. **Opt-out keyword?** (§3.5) Handled first.
2. **Conversation:** the most recent message **sent to N by phone P** within
   `inbound_link_days` (default 7) decides the client and the message replied to. Only
   messages that really went out count (status `sent`, `delivered` or `undelivered`), not
   queued, failed or expired ones: the person cannot be answering a message they never got.
   A reply to a message the **administrator** sent (from the admin page, no client) is a reply to
   the administrator: linked to that message, shown as `reply` with client "admin", delivered to
   no client, kept `retention_days`; the administrator may still assign it to a client. A reply
   goes back to the number that sent the message, so it normally arrives on the same phone.
   With several phones, one person may have received messages of different clients from
   different SIMs: each SIM's replies link to that SIM's last message, which is what the
   person is answering.
3. **Otherwise: unassigned.** Operator messages, personal messages, wrong numbers. They stay
   in an "Unassigned" inbox in the admin pages, kept `inbound_unassigned_days` (default 7).
   The administrator may assign one to a client by hand.

Messages from **short or alphanumeric senders** (the operator, banks, services) are never
linked to a client: they go to the phone's page as **SIM messages** (§3.7). This is where a
"credit low" or "plan expires" warning becomes visible.

### 3.4 Delivery to the client

Each client chooses, on its page (new card **Incoming messages**), one or more ways:

| Way | How |
|---|---|
| **Webhook (JSON)** | `POST {url}` with `{"id","from","to","text","received_at","parts","in_reply_to"}` (`in_reply_to` = the id of the message sent that it answers, as returned when it was queued). Header `X-Smsbridge-Signature: sha256=<HMAC of the body with the client's webhook secret>` and `X-Smsbridge-Timestamp`. |
| **Kannel style** | `GET` (or `POST`) on a URL with Kannel placeholders: `%p` sender, `%P` receiver (the phone's number, if known), `%b` text as received (`%a` is also accepted; it joins the words with single spaces), `%t` time, `%I` message id — for applications that already speak Kannel's MO. |
| **Pull** | `GET /api/v1/inbound?after=<id>` (HTTP Basic, as the JSON API) returns the next messages in order; `POST /api/v1/inbound/ack` with the ids confirms them. For clients that cannot receive webhooks. |
| **E-mail** | Forward to an address (needs `mail_from` and PHP mail or SMTP in the configuration). Useful for a person who just wants to read replies. |

- **Retries** (webhook and Kannel style): any answer other than 2xx, or no answer in 10 s,
  is retried by the cron after 1, 5, 15, 60 minutes, then every 6 hours up to 3 days; then
  the message is marked "not delivered to the client" and shown in red in the inbox.
- The client's own page (§3.7) shows the delivery settings it needs on its side, in the
  **Gateway settings** card: the pull addresses, the webhook URL the administrator set and
  whether it is signed. The webhook secret is shown only to the administrator, once.
- **Reply in the response** (Kannel and Twilio style, optional per client): if the webhook
  answers `200` with `{"reply": "…"}` (or, Kannel style, a non-empty text body), that text
  is queued back to the sender as a normal message of that client, with the usual limits.

### 3.5 Opt-out (STOP)

- Keywords (whole message, case and accents ignored): `STOP`, `PARAR`, `SAIR`, `CANCELAR`,
  `UNSUBSCRIBE` → the number goes on that **client's** opt-out list. `START`, `INICIAR`
  → removed. The lists of keywords are configurable.
- A message of that client to an opted-out number fails at once with `recipient opted out`
  (HTTP 400 on the Kannel and JSON interfaces, with the reason), costs nothing and does not
  reach a phone.
- Optional confirmation SMS ("You will receive no more messages from <client>. Send START
  to undo."), off by default because it costs an SMS.
- Opt-out is per client (the client that the STOP was linked to, §3.3); a STOP that links to
  no client is applied to none (unassigned, or a reply to the administrator) for the administrator
  to decide.
- The client is told through its delivery way (`"type": "opt_out"` in the webhook) and
  the client page lists opted-out numbers (masked), with a button to remove one.
- An opt-out is kept while the client exists (it must keep working); deleting the client
  deletes its list. A number removed by `START` or by hand is deleted, not just marked.

### 3.6 Automatic reply

Optional per client: a fixed text, e.g. "This number does not receive messages. Please
contact us at …". Sent **at most once per number per 24 hours**, never to short or
alphanumeric senders and never in answer to an automatic-looking message, so two
automated systems cannot loop. It counts against the client's limits like any message.

### 3.7 Admin pages and the client's page

- **Inbox** (new page, from the dashboard): all incoming messages, newest first, with the
  same filters as the message history (client, phone, status, date, number) and a Refresh
  button. Status: delivered to client / retrying / not delivered / unassigned / opt-out.
- **Conversation view:** for one number and client, sent and received messages together in
  time order (text shown only while kept, §3.8).
- **Unassigned:** list with "Assign to client…" and "Delete".
- **Client page**, new card **Incoming messages** (autosave, as the other cards): ways of
  delivery and their settings, webhook secret (generated, shown once, with copy button),
  reply-in-response on/off, automatic reply text, opt-out list.
- **Phone page**, new card **SIM messages**: the last messages from short or alphanumeric
  senders (operator notices), so credit and plan warnings are seen; optional highlight
  when the text matches words like "saldo", "credit", "balance", "expira", "expires".
- **Dashboard:** count of incoming messages today and of messages not delivered to clients.

**Client's own page** (signed in with its username and password, as today):

- **Indicators:** incoming messages next to the sent ones (received today, waiting to be
  delivered to the application, not delivered).
- **Incoming** card, with the same filters and Live/Static as the history: the replies
  linked to this client, newest first, and a link to the conversation with each number
  (its own messages only). Unassigned and SIM messages are never shown to a client.
- **Gateway settings:** the receiving part, as in §3.4.
- **Opt-outs:** the client's list (masked), read-only; removing a number stays with the
  administrator, so a client cannot undo a person's STOP by itself.

### 3.8 Privacy and retention

- *(Changed when built: all message text, sent and received, is now stored encrypted and kept
  for the number of days each client chooses on its page, up to 90; see `protocol.md` §5.
  `inbound_keep_days` no longer exists.)*
- Incoming text is kept until delivered to the client, then for `inbound_keep_days`
  (default 7, 0 = erase at once), then erased; metadata follows `retention_days`.
- If delivery gives up (§3.4, after 3 days), the text is kept for `inbound_keep_days` more
  from that moment, so the administrator can still read it or retry by hand, and then
  erased like any other.
- Unassigned messages: `inbound_unassigned_days` (default 7), then deleted entirely —
  they may be personal messages that have nothing to do with any client.
- SIM messages: the last 20 per phone.
- Numbers shown masked in lists; full number only in the conversation view.
- The admin page says plainly that the gateway phone's own SMS app still keeps its copy.

### 3.9 Data model

**`inbound_messages`**

| Column | |
|---|---|
| `uid` | id from the device (unique) |
| `device_id`, `sim` | where it arrived |
| `sender` | number or alphanumeric sender |
| `text` | erased per §3.8 |
| `parts`, `received_at`, `created_at` | |
| `kind` | `reply` / `unassigned` / `opt_out` / `opt_in` / `sim` |
| `client_id`, `in_reply_to` | link (§3.3), may be null |
| `delivery_status` | `pending` / `delivered` / `retrying` / `failed` / `none` |
| `attempts`, `next_attempt_at`, `last_error` | delivery retries |

**`opt_outs`**: `client_id`, `number`, `created_at`, `source` (keyword / admin).
**`client_inbound`** (or columns on `clients`): webhook URL and secret, Kannel URL, pull on/off,
e-mail, reply-in-response, automatic reply text.

### 3.10 Limits and safety

- Incoming messages never count against sending limits (only replies they cause do).
- Per phone: at most 120 incoming messages per minute accepted; beyond that the device is
  told to retry later (protects the server from a flood to the SIM).
- Text limited to 10 concatenated parts (about 1 600 characters).
- Webhook URLs must be `https://` (an `http://` URL is allowed only with a warning) and are
  never called on private addresses unless the configuration allows it (avoids using the
  server to reach internal networks).
- The same rule applies to the **status callbacks that already exist** (`callback_url`,
  `dlr-url`, sent by `http_call` in `queue.php`), which today accept any `http(s)` address:
  phase 1 brings them in line, so both directions follow one rule.

## 4. Phases

1. **Capture and inbox:** app permissions (`RECEIVE_SMS`, `READ_SMS`), forwarding and the
   inbox sweep after start, `POST /device/v1/inbound`, `inbound_messages`, number
   normalisation and linking (§3.3), Inbox and Unassigned pages, SIM messages card,
   retention, private-address rule for the existing status callbacks.
2. **Delivery to clients:** webhook with signature and retries, pull API, Kannel style;
   client card in the admin; **Incoming** card and indicators on the client's own page;
   dashboard counters; documentation in `protocol.md` and the integration guide.
3. **Opt-out and automatic reply.**
4. **Reply in the webhook response; e-mail forwarding.**
5. **ESP32 firmware** support (when the firmware itself exists).

Each phase adds its checks to `server/tests/run.php` (number normalisation, linking rules,
retries and backoff, signature, opt-out blocking, retention, flood limit, a client never
seeing another client's or unassigned messages).

## 5. Open questions

1. Opt-out keywords in which languages by default (PT and EN proposed)?
2. Keep message text of incoming SMS at all after delivery (`inbound_keep_days` default 7
   or 0)?
3. E-mail forwarding needs outgoing mail from the server: SMTP settings in `config.php`, or
   only PHP `mail()`?
4. Should SIM messages from the operator also be forwarded to a chosen client or address
   (e.g. to warn whoever pays the SIM's credit)?
5. Dual-SIM phones: forward incoming SMS from the sending SIM only (proposed default), or
   from both?
