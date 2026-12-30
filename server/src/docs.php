<?php
// lmg-smsbridge — integration guide for external applications (public page at /docs).

declare(strict_types=1);

namespace SmsBridge;

/** Code block with a copy button. */
function code(string $lang, string $src): string
{
    return '<div class="code"><div class="code-head"><span>' . h($lang) . '</span>'
        . '<button type="button" class="copy" onclick="copyCode(this)">Copy</button></div><pre><code>'
        . h(trim($src, "\n")) . '</code></pre></div>';
}

/** This server's full address, as the browser reached it (e.g. https://example.com/lmg-smsbridge). */
function base_url(string $base): string
{
    return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $base;
}

function docs_page(string $base): void
{
    $url = base_url($base);
    $cfg = config();
    $fill = fn(string $s) => str_replace('{BASE}', $url, $s);
    $c = fn(string $lang, string $src) => code($lang, $fill($src));

    $body = '<header><h1>' . brand_mark() . 'LMG-smsBridge · Integration guide</h1></header>'
        . '<nav class="toc card"><b>Contents</b><ol>'
        . '<li><a href="#overview">How it works</a></li><li><a href="#credentials">Credentials</a></li>'
        . '<li><a href="#text">Text, accents and long messages</a></li><li><a href="#json">Sending with the JSON API</a></li>'
        . '<li><a href="#kannel">Sending with the Kannel interface</a></li><li><a href="#results">Getting the result</a></li>'
        . '<li><a href="#limits">Limits, waiting and expiry</a></li><li><a href="#errors">Errors and retries</a></li>'
        . '<li><a href="#statuses">Status reference</a></li><li><a href="#inbound">Receiving replies</a></li></ol></nav>'

        . '<section class="card" id="overview"><h2>1. How it works</h2>'
        . '<p>Your application hands a message to this server; the server keeps it in a queue; an Android phone '
        . 'paired with the server takes it, sends it with its own SIM card and reports what happened. '
        . 'Accepting a message (HTTP 202) only means it is <b>queued</b> — the result comes later.</p>'
        . '<pre class="flow">your app ──HTTP──▶ ' . h($url) . ' ──queue──▶ phone ──SMS──▶ recipient
                     ◀── status: callback, delivery report or polling ──</pre>'
        . '<p>Base address of this server: <code>' . h($url) . '</code>. Always with <code>https://</code>: the password travels with every request, so the server '
        . 'refuses plain HTTP with <b>403</b> instead of redirecting.</p></section>'

        . '<section class="card" id="credentials"><h2>2. Credentials</h2>'
        . '<p>Each application is a <b>client</b> with its own username and password, created by the administrator '
        . 'of this server. Keep the password in your application\'s secret store, never in its code.</p>'
        . '<ul><li>JSON API: HTTP Basic authentication (<code>Authorization: Basic …</code>).</li>'
        . '<li>Kannel interface: <code>username</code> and <code>password</code> parameters — send them with '
        . '<code>POST</code>, so they do not end up in web server logs.</li>'
        . '<li>Web page: with the same username and password, sign in at <a href="' . h($url) . '/admin">'
        . h($url) . '/admin</a> to see your indicators and history, and to send an SMS by hand.</li>'
        . '<li>After ' . (int) $cfg['lockout_failures'] . ' failed sign-ins from one address in '
        . duration((int) $cfg['lockout_window']) . ', that address is refused (HTTP 429) for '
        . duration((int) $cfg['lockout_seconds']) . ', even with the right password.</li></ul></section>'

        . '<section class="card" id="text"><h2>3. Text, accents and long messages</h2>'
        . '<p>Send the text as UTF-8; numbers in international format (<code>+351912345678</code>; '
        . '<code>00351…</code> is also accepted). A number whose length does not fit its country code '
        . '(e.g. <code>+912345678</code>, a Portuguese number without <code>+351</code>) is refused with the reason'
        . (($dcc = preg_replace('/\D/', '', (string) $cfg['default_country_code'])) !== ''
            ? '; a number without <code>+</code> or <code>00</code> gets <code>+' . $dcc . '</code>' : '')
        . '. The text may have up to <b>' . (int) $cfg['max_text_length']
        . ' characters</b>.</p>'
        . '<p>An SMS carries 160 characters of the basic GSM alphabet. <b>A single character outside it '
        . 'switches the whole message to Unicode</b>, which carries only 70. Longer texts are split into parts '
        . 'that the recipient\'s phone joins into one message; each part loses a few characters to the joining '
        . 'information.</p>'
        . '<table><tr><th>Alphabet</th><th>1 SMS</th><th>Each part of a longer text</th></tr>'
        . '<tr><td>GSM (basic)</td><td>160 characters</td><td>153 characters</td></tr>'
        . '<tr><td>Unicode</td><td>70 characters</td><td>67 characters</td></tr></table>'
        . '<p>The GSM alphabet has some accented letters — <code>é è ù ì ò à Ç Ä Ö Ñ Ü ä ö ñ ü</code> — '
        . 'but not, for example, <code>á í ó ú ã õ â ê ô ç</code> (lower-case) or emoji. So '
        . '“Olá, o seu código é 482913” goes as Unicode: still one SMS, but a 75-character Portuguese text '
        . 'needs two. The characters <code>^ { } [ ] ~ | € \\</code> are GSM but count as two.</p>'
        . '<p>Tip: for one-time codes, keep the text short and without accents outside the GSM alphabet, '
        . 'to stay within one SMS.</p>'
        . '<p><b>Limits count SMS, that is, parts:</b> a message split in 3 parts counts as 3 SMS towards the '
        . 'client\'s and the phone\'s limits, as the operator counts it (see <a href="#limits">Limits</a>). '
        . 'The admin page shows the parts of each message. The number of parts is the server\'s estimate; the '
        . 'phone does the actual splitting and, rarely, may need one part more or less.</p></section>'

        . '<section class="card" id="json"><h2>4. Sending with the JSON API</h2>'
        . '<p><code>POST /api/v1/messages</code> with a JSON body:</p>'
        . '<table><tr><th>Field</th><th></th></tr>'
        . '<tr><td><code>to</code></td><td>receiver, or a list of receivers</td></tr>'
        . '<tr><td><code>text</code></td><td>message text</td></tr>'
        . '<tr><td><code>from</code></td><td>optional; stored only — the SMS always comes from the phone\'s number</td></tr>'
        . '<tr><td><code>callback_url</code></td><td>optional; every status change is POSTed there (see <a href="#results">Getting the result</a>)</td></tr></table>'
        . '<p>Answer <b>202</b> with one id per receiver — keep it to match the status later:</p>'
        . $c('json', '{"messages": [{"id": "9f2c41d0e7a84b6c9a1e5b3f0c2d8e71", "to": "+351912345678", "status": "queued"}]}')
        . '<h3>curl</h3>' . $c('bash', <<<'TXT'
curl -u myapp:SECRET -H "Content-Type: application/json" \
  -d '{"to": "+351912345678", "text": "Your code is 482913", "callback_url": "https://myapp.example/sms/status?token=CALLBACK_SECRET"}' \
  {BASE}/api/v1/messages
TXT)
        . '<h3>PHP</h3>' . $c('php', <<<'TXT'
<?php
$ch = curl_init('{BASE}/api/v1/messages');
curl_setopt_array($ch, [
    CURLOPT_USERPWD => 'myapp:' . getenv('SMS_PASSWORD'),
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode([
        'to' => '+351912345678',
        'text' => 'Your code is 482913',
        'callback_url' => 'https://myapp.example/sms/status?token=' . getenv('SMS_CALLBACK_SECRET'),
    ]),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
]);
$body = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
if ($status !== 202) {
    throw new RuntimeException("SMS refused ($status): $body");
}
$messageId = json_decode($body, true)['messages'][0]['id'];   // store it with your record
TXT)
        . '<h3>Python</h3>' . $c('python', <<<'TXT'
import os, requests

r = requests.post(
    "{BASE}/api/v1/messages",
    auth=("myapp", os.environ["SMS_PASSWORD"]),
    json={
        "to": "+351912345678",
        "text": "Your code is 482913",
        "callback_url": "https://myapp.example/sms/status?token=" + os.environ["SMS_CALLBACK_SECRET"],
    },
    timeout=15,
)
if r.status_code != 202:
    raise RuntimeError(f"SMS refused ({r.status_code}): {r.text}")
message_id = r.json()["messages"][0]["id"]   # store it with your record
TXT)
        . '<h3>JavaScript (Node.js 18+)</h3>' . $c('javascript', <<<'TXT'
const auth = 'Basic ' + Buffer.from(`myapp:${process.env.SMS_PASSWORD}`).toString('base64');

const res = await fetch('{BASE}/api/v1/messages', {
  method: 'POST',
  headers: { Authorization: auth, 'Content-Type': 'application/json' },
  body: JSON.stringify({
    to: '+351912345678',
    text: 'Your code is 482913',
    callback_url: `https://myapp.example/sms/status?token=${process.env.SMS_CALLBACK_SECRET}`,
  }),
  signal: AbortSignal.timeout(15000),
});
if (res.status !== 202) throw new Error(`SMS refused (${res.status}): ${await res.text()}`);
const { messages: [{ id: messageId }] } = await res.json();   // store it with your record
TXT)
        . '</section>'

        . '<section class="card" id="kannel"><h2>5. Sending with the Kannel interface</h2>'
        . '<p>For applications that already speak to a Kannel gateway (“generic HTTP SMS gateway”): '
        . '<code>POST</code> (form) or <code>GET</code> to <code>/cgi-bin/sendsms</code>.</p>'
        . '<table><tr><th>Parameter</th><th></th></tr>'
        . '<tr><td><code>username</code>, <code>password</code></td><td>client credentials (<code>user</code>, <code>pass</code> also accepted); '
        . 'or leave them out and use HTTP Basic. Prefer <code>POST</code>: with <code>GET</code> the password is in the URL, '
        . 'and web server logs keep URLs</td></tr>'
        . '<tr><td><code>to</code></td><td>receiver; several separated by spaces (at most ' . (int) $cfg['max_recipients'] . ')</td></tr>'
        . '<tr><td><code>text</code></td><td>message text (UTF-8, or set <code>charset</code>)</td></tr>'
        . '<tr><td><code>from</code></td><td>optional; stored only</td></tr>'
        . '<tr><td><code>dlr-url</code></td><td>optional delivery report address (see <a href="#results">Getting the result</a>)</td></tr>'
        . '<tr><td><code>dlr-mask</code></td><td>reports wanted: 1 delivered + 2 not delivered + 8 sent + 16 failed (27 = all); default 19 when only <code>dlr-url</code> is given</td></tr></table>'
        . '<p>Answer <b>202</b> <code>0: Accepted for delivery</code>, with the message id in the '
        . '<code>X-Message-Id</code> header (several ids comma-separated). Errors: 400 with the reason '
        . '(<code>Missing receiver number</code>, <code>Invalid receiver number</code> followed by why, <code>Missing text</code>, '
        . '<code>Text too long</code>, <code>Too many receivers</code>), 403 <code>Authorization failed for sendsms</code>, '
        . '429 when locked out or when too many of your messages are waiting.</p>'
        . '<h3>curl</h3>' . $c('bash', <<<'TXT'
curl -i {BASE}/cgi-bin/sendsms \
  --data-urlencode "username=myapp" \
  --data-urlencode "password=SECRET" \
  --data-urlencode "to=+351912345678" \
  --data-urlencode "text=Olá! O seu código é 482913" \
  --data-urlencode "dlr-mask=27" \
  --data-urlencode "dlr-url=https://myapp.example/sms/dlr?token=CALLBACK_SECRET&ref=42&type=%d&id=%I"
TXT)
        . '<h3>Python</h3>' . $c('python', <<<'TXT'
import os, requests

r = requests.post("{BASE}/cgi-bin/sendsms", timeout=15, data={
    "username": "myapp",
    "password": os.environ["SMS_PASSWORD"],
    "to": "+351912345678",
    "text": "Olá! O seu código é 482913",
    "dlr-mask": 27,
    "dlr-url": "https://myapp.example/sms/dlr?token=" + os.environ["SMS_CALLBACK_SECRET"] + "&ref=42&type=%d&id=%I",
})
if r.status_code != 202:
    raise RuntimeError(f"SMS refused ({r.status_code}): {r.text.strip()}")
message_id = r.headers["X-Message-Id"]
TXT)
        . '</section>'

        . '<section class="card" id="results"><h2>6. Getting the result</h2>'
        . '<p>Three ways, from best to simplest. Callbacks are called again until your address answers 2xx '
        . '(up to 10 times, from 30 seconds to a few hours apart), so <b>handle repeats</b> (store the status, '
        . 'do not count events) and answer quickly. Callbacks are not signed: put a secret token in the address '
        . 'and check it, and use HTTPS.</p>'
        . '<h3>a) JSON callback (<code>callback_url</code>)</h3>'
        . '<p>A <code>POST</code> with a JSON body on every status change:</p>'
        . $c('json', '{"id": "9f2c41d0e7a84b6c9a1e5b3f0c2d8e71", "to": "+351912345678", "status": "delivered", "error": "", "at": "2026-11-27T10:15:02+00:00"}')
        . '<h4>PHP receiver</h4>' . $c('php', <<<'TXT'
<?php
// https://myapp.example/sms/status?token=…
if (!hash_equals(getenv('SMS_CALLBACK_SECRET'), (string) ($_GET['token'] ?? ''))) {
    http_response_code(403);
    exit;
}
$event = json_decode(file_get_contents('php://input'), true);
// $event['status']: sent | delivered | undelivered | failed | expired
save_sms_status($event['id'], $event['status'], $event['error'], $event['at']);   // your code
http_response_code(204);
TXT)
        . '<h4>Python receiver (Flask)</h4>' . $c('python', <<<'TXT'
import hmac, os
from flask import Flask, abort, request

app = Flask(__name__)

@app.post("/sms/status")
def sms_status():
    if not hmac.compare_digest(request.args.get("token", ""), os.environ["SMS_CALLBACK_SECRET"]):
        abort(403)
    event = request.get_json()
    save_sms_status(event["id"], event["status"], event["error"], event["at"])   # your code
    return "", 204
TXT)
        . '<h3>b) Kannel delivery report (<code>dlr-url</code>)</h3>'
        . '<p>A <code>GET</code> to your address after replacing: <code>%d</code> report type (1 delivered, '
        . '2 not delivered, 8 sent, 16 failed or expired), <code>%I</code> message id, <code>%p</code> receiver, '
        . '<code>%P</code> sender, <code>%t</code> time (YYYY-MM-DD HH:MM:SS), <code>%T</code> Unix time, '
        . '<code>%A</code> reply text (<code>OK</code> or the error).</p>'
        . $c('php', <<<'TXT'
<?php
// https://myapp.example/sms/dlr?token=…&ref=42&type=%d&id=%I
if (!hash_equals(getenv('SMS_CALLBACK_SECRET'), (string) ($_GET['token'] ?? ''))) {
    http_response_code(403);
    exit;
}
$status = [1 => 'delivered', 2 => 'undelivered', 8 => 'sent', 16 => 'failed'][(int) ($_GET['type'] ?? 0)] ?? 'unknown';
save_sms_status((string) $_GET['id'], $status);   // your code; ref=42 is your own reference
http_response_code(200);
TXT)
        . '<h3>c) Asking for the status (polling)</h3>'
        . '<p><code>GET /api/v1/messages/{id}</code> with the same credentials:</p>'
        . $c('json', '{"id": "9f2c41d0e7a84b6c9a1e5b3f0c2d8e71", "to": "+351912345678", "status": "sent", "error": "", '
            . '"created_at": "2026-11-27T10:14:55+00:00", "sent_at": "2026-11-27T10:14:58+00:00", "delivered_at": null}')
        . $c('python', <<<'TXT'
import os, time, requests

FINAL = {"delivered", "undelivered", "failed", "expired"}

def wait_for_result(message_id, timeout=300):
    """Polls every 5 seconds until a final status, or gives up after `timeout` seconds."""
    deadline = time.time() + timeout
    while time.time() < deadline:
        s = requests.get(f"{BASE}/api/v1/messages/{message_id}",
                         auth=("myapp", os.environ["SMS_PASSWORD"]), timeout=15).json()
        if s["status"] in FINAL:
            return s
        time.sleep(5)
    return s   # still queued, on the phone or sent: decide in your application
TXT)
        . '<p>Poll gently (every 5–10 seconds) and stop at a final status. Not every operator returns delivery '
        . 'reports: <code>sent</code> may be the last status a message ever gets.</p></section>'

        . '<section class="card" id="limits"><h2>7. Limits, waiting and expiry</h2>'
        . '<p>The administrator can set, for your client and for each phone: messages per 1 hour, 1 day, '
        . '7 days and 30 days, a minimum gap between messages and a sending window (e.g. 08:00–22:00). '
        . '<b>A message over a limit is still accepted (202) and waits in the queue</b> until the limit allows it. '
        . 'Your client also has a <b>message lifetime</b>: a message that waits longer than that becomes '
        . '<code>expired</code> and is never sent — for one-time codes this is what you want.</p>'
        . '<p>What counts towards the limits: the <b>SMS parts</b> of each message handed to a phone, sent or '
        . 'delivered — a 3-part message counts as 3. Failed messages do not count. A message with more parts than '
        . 'a limit allows is not stuck: it goes as soon as nothing else is counted in that window.</p></section>'

        . '<section class="card" id="errors"><h2>8. Errors and retries</h2>'
        . '<table><tr><th>HTTP</th><th>Meaning</th><th>What to do</th></tr>'
        . '<tr><td>202</td><td>queued</td><td>store the id; wait for the result</td></tr>'
        . '<tr><td>400</td><td>invalid number, missing or too long text, more than ' . (int) $cfg['max_recipients'] . ' receivers</td><td>fix the request; do not retry as is</td></tr>'
        . '<tr><td>401 / 403</td><td>wrong or missing credentials, or client suspended</td><td>check the credentials; do not retry in a loop (it leads to a lockout)</td></tr>'
        . '<tr><td>429</td><td>address locked after failed sign-ins, or ' . (int) $cfg['max_queued_per_client'] . ' of your messages already '
        . 'waiting (nothing of the request was queued)</td><td>wait <code>Retry-After</code> seconds</td></tr>'
        . '<tr><td>409</td><td>the <code>Idempotency-Key</code> was used for a different request, or is still being processed</td>'
        . '<td>use a new key for a new request</td></tr>'
        . '<tr><td>5xx, timeout</td><td>server or network problem</td><td>retry later with growing waits</td></tr></table>'
        . '<p>If a request times out you cannot know whether the message was queued. On the JSON API, send an '
        . '<code>Idempotency-Key</code> header (any id of yours, up to 64 characters, e.g. the order number): retrying with the '
        . 'same key and body within 24 hours returns the first answer and queues nothing twice. On the Kannel interface a retry '
        . 'may send the message twice. A phone that took a message and went silent before reporting it leaves it '
        . '<code>uncertain</code>; whether it is then sent again (a duplicate is possible) or failed is set for your client '
        . 'by the administrator.</p></section>'

        . '<section class="card" id="statuses"><h2>9. Status reference</h2>'
        . '<table><tr><th>Status</th><th>Meaning</th><th>Final</th></tr>'
        . '<tr><td><code>queued</code></td><td>waiting for a phone (or for a limit)</td><td>no</td></tr>'
        . '<tr><td><code>leased</code></td><td>taken by a phone, being sent</td><td>no</td></tr>'
        . '<tr><td><code>uncertain</code></td><td>the phone took it and went silent: it may have been sent; waiting for that '
        . 'phone\'s report, then sent again or failed</td><td>no</td></tr>'
        . '<tr><td><code>sent</code></td><td>the phone sent it to the operator</td><td>no — may stay so if the operator gives no report</td></tr>'
        . '<tr><td><code>delivered</code></td><td>the operator confirmed delivery to the recipient</td><td>yes</td></tr>'
        . '<tr><td><code>undelivered</code></td><td>the operator could not deliver it</td><td>yes</td></tr>'
        . '<tr><td><code>failed</code></td><td>the phone could not send it, or never reported back, or it was cancelled; see <code>error</code></td><td>yes</td></tr>'
        . '<tr><td><code>expired</code></td><td>waited longer than the client\'s message lifetime</td><td>yes</td></tr></table>'
        . '<p class="muted">The text of your messages, sent and received, is stored encrypted and kept for the number of days '
        . 'you choose on your page (' . (int) $cfg['text_days'] . ' unless you change it; empty = for ever, 0 = erased as soon as a '
        . 'message is final); the rest is kept for ' . (int) $cfg['retention_days'] . ' days, or as long as its text.</p></section>'

        . '<section class="card" id="inbound"><h2>10. Receiving replies</h2>'
        . '<p>People may answer your messages. The phone forwards every SMS it receives; a reply is linked to your '
        . 'application when it comes from a number your application wrote to, through the same phone, in the last '
        . (int) $cfg['inbound_link_days'] . ' days. You get it in the ways the administrator set for your client '
        . '(several may be on), and it is always on your page at <code>' . h($url) . '/admin</code>.</p>'
        . $c('json', '{"type": "reply", "id": "c1d0…", "seq": 812, "from": "+351912345678", "text": "OK, thanks",
 "received_at": "2026-11-29T10:15:02+00:00", "parts": 1, "in_reply_to": "9f2c…"}')
        . '<table><tr><th>Field</th><th></th></tr>'
        . '<tr><td><code>type</code></td><td><code>reply</code>, <code>opt_out</code> (the person sent STOP) or <code>opt_in</code> (START)</td></tr>'
        . '<tr><td><code>in_reply_to</code></td><td>the id of your message it answers, as returned when it was queued</td></tr>'
        . '<tr><td><code>seq</code></td><td>increasing number, for the pull API</td></tr>'
        . '<tr><td><code>text</code></td><td><code>null</code> once erased (after the days you chose for message text)</td></tr></table>'
        . '<h3>Webhook</h3><p>Each item is <code>POST</code>ed as JSON to your URL. Answer any 2xx; otherwise it is retried after '
        . '1, 5, 15 and 60 minutes, then every 6 hours, for up to 3 days. When the administrator gave you a webhook secret, '
        . 'check the signature: HMAC-SHA256 of <code>&lt;timestamp&gt;.&lt;body&gt;</code>, with the timestamp from '
        . '<code>X-Smsbridge-Timestamp</code>, compared with <code>X-Smsbridge-Signature: sha256=…</code>.</p>'
        . $c('php', '$body = file_get_contents(\'php://input\');
$ts = $_SERVER[\'HTTP_X_SMSBRIDGE_TIMESTAMP\'] ?? \'\';
$sig = \'sha256=\' . hash_hmac(\'sha256\', $ts . \'.\' . $body, getenv(\'SMS_WEBHOOK_SECRET\'));
if (!hash_equals($sig, $_SERVER[\'HTTP_X_SMSBRIDGE_SIGNATURE\'] ?? \'\') || abs(time() - (int) $ts) > 300) {
    http_response_code(403);
    exit;
}
$msg = json_decode($body, true);   // store it, keyed by $msg[\'id\'] (a retry may send it again)
http_response_code(204);')
        . '<h3>Kannel style</h3><p>A <code>GET</code> on your URL with <code>%p</code> sender, <code>%b</code> text, '
        . '<code>%t</code> time, <code>%T</code> Unix time, <code>%I</code> id, <code>%k</code> first word and <code>%y</code> type, '
        . 'e.g. <code>https://myapp.example/mo?from=%p&amp;text=%b&amp;id=%I</code>. Same retries.</p>'
        . '<h3>Pull</h3><p>Ask for what came after the last <code>seq</code> you have, then confirm the ids:</p>'
        . $c('bash', 'curl -u myapp:PASSWORD "{BASE}/api/v1/inbound?after=0&limit=50"
# {"messages": [ … ], "next_after": 815}
curl -u myapp:PASSWORD -H "Content-Type: application/json" -d \'{"ids": ["c1d0…"]}\' \\
  {BASE}/api/v1/inbound/ack')
        . '<h3>STOP</h3><p>A person who answers <code>' . h(implode('</code>, <code>', $cfg['optout_keywords'])) . '</code> '
        . 'gets no more messages from your application: sending to that number is refused with <b>400</b> '
        . '<code>Recipient opted out</code>, and nothing of that request is queued. <code>'
        . h(implode('</code> or <code>', $cfg['optin_keywords'])) . '</code> undoes it. You are told with an item of type '
        . '<code>opt_out</code> / <code>opt_in</code>.</p></section>';

    page('Integration guide · LMG-smsBridge', $body);
}

/** The welcome page at the server's root: what this is, and where to go. */
function home_page(string $base): void
{
    $admin = $base . '/admin';
    $docs = $base . '/docs';
    page('LMG-smsBridge · SMS gateway', '<header><h1>' . brand_mark() . 'LMG-smsBridge</h1><span class="hlinks">'
        . '<a href="' . h($docs) . '">Integration guide</a><a class="btn" href="' . h($admin) . '">Sign in</a></span></header>'

        . '<section class="card"><h2>An SMS gateway of your own</h2>'
        . '<p>LMG-smsBridge lets applications send SMS through an Android phone with an ordinary SIM card. '
        . 'An application hands its messages to this server; a phone paired with it sends them, one by one, '
        . 'and reports whether each one was sent and delivered.</p>'
        . '<pre class="flow">application ──HTTP──▶ this server ──queue──▶ phone ──SMS──▶ recipient</pre></section>'

        . '<section class="card"><h2>How it works</h2><div class="fields">'
        . '<div><h3>Applications</h3><p class="muted">Send through a JSON API or a Kannel-compatible interface, '
        . 'each with its own username, password and limits.</p></div>'
        . '<div><h3>This server</h3><p class="muted">Keeps the queue, applies the limits and sending hours, '
        . 'retries, shares the work between phones and keeps the history.</p></div>'
        . '<div><h3>The phone</h3><p class="muted">The LMG-smsBridge app sends each message with its SIM card '
        . 'and reports the result, so the application can follow it.</p></div></div></section>'

        . '<section class="card"><h2>Where to go</h2><div class="fields">'
        . '<div><h3><a href="' . h($admin) . '">Sign in</a></h3><p class="muted">The administrator (username '
        . '<code>admin</code>) manages phones, clients and limits. A client signs in with its own username and '
        . 'password to see its indicators and history and to send an SMS.</p></div>'
        . '<div><h3><a href="' . h($docs) . '">Integration guide</a></h3><p class="muted">For developers: how an '
        . 'application sends messages and gets their results.</p></div></div></section>'

        . '<p class="muted" style="text-align:center">LMG-smsBridge ' . h(VERSION) . ' · LMG-Systems</p>');
}
