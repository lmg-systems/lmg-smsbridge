<?php
// lmg-smsbridge — incoming SMS: what the phones forward, linking to clients, opt-out, automatic reply,
// delivery to the clients (webhook, Kannel style, pull) and retention. See docs/inbound-sms.md.

declare(strict_types=1);

namespace SmsBridge;

const INBOUND_KINDS = ['reply' => 'reply', 'unassigned' => 'unassigned', 'opt_out' => 'opt-out', 'opt_in' => 'opt-in',
    'sim' => 'SIM message'];

const DELIVERY_LABELS = ['none' => 'on the page', 'pending' => 'to deliver', 'retrying' => 'retrying',
    'waiting' => 'waiting for pull', 'delivered' => 'delivered', 'failed' => 'not delivered'];

/** Minutes between delivery attempts; after the last, every 6 hours until 3 days have passed. */
const INBOUND_RETRY_MINUTES = [1, 5, 15, 60];
const INBOUND_GIVE_UP = 3 * 86400;

/**
 * The sender as the server stores it. Alphanumeric and short senders (the operator, banks, services)
 * stay as they are; a number becomes international: the form the phone worked out from its network
 * (when valid), else check_number() with default_country_code. Returns [sender, is a phone number].
 */
function inbound_sender(string $raw, string $e164): array
{
    $raw = trim($raw);
    if (preg_match('/[A-Za-z]/', $raw)) {
        return [mb_substr($raw, 0, 64), false];
    }
    $digits = preg_replace('/\D/', '', $raw);
    if (strlen($digits) <= 6 && !str_starts_with($raw, '+')) {
        return [$digits, false];
    }
    if (preg_match('/^\+[1-9][0-9]{6,14}$/', $e164)) {
        return [$e164, true];
    }
    $n = check_number($raw)[0];
    return $n !== null ? [$n, true] : [mb_substr($raw, 0, 64), false];
}

/** "STOP", " stop! ", "Parar." → "STOP" / "PARAR": the whole message, case, accents and punctuation ignored. */
function keyword_of(string $text): string
{
    $t = trim($text);
    if (class_exists('Normalizer')) {
        $t = preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($t, \Normalizer::FORM_D));
    }
    return strtoupper(trim((string) preg_replace('/[^\p{L}\p{N} ]+/u', '', $t)));
}

function in_keywords(string $word, array $list): bool
{
    return $word !== '' && in_array($word, array_map(fn($k) => keyword_of((string) $k), $list), true);
}

/** The client's opt-out list holds this number (the person sent STOP to it). */
function opted_out(int $clientId, string $number): bool
{
    return $clientId > 0 && (bool) val('SELECT COUNT(*) FROM opt_outs WHERE client_id = ? AND number = ?', [$clientId, $number]);
}

/** Of these numbers, the ones that opted out of this client's messages. */
function opted_out_numbers(int $clientId, array $numbers): array
{
    return array_values(array_filter($numbers, fn($n) => opted_out($clientId, $n)));
}

/**
 * Puts a number on a client's opt-out list and fails what that client still has queued for it, so nothing
 * goes out after the STOP. A message a phone already holds cannot be called back.
 */
function add_opt_out(int $clientId, string $number, string $source, int $now): void
{
    if (!opted_out($clientId, $number)) {
        q('INSERT INTO opt_outs (client_id, number, created_at, source) VALUES (?, ?, ?, ?)', [$clientId, $number, $now, $source]);
    }
    foreach (q("SELECT * FROM messages WHERE client_id = ? AND to_number = ? AND status = 'queued'", [$clientId, $number])
                 ->fetchAll() as $m) {
        cancel_queued($m, OPTED_OUT_ERROR);
    }
}

/**
 * The clients a message from $number to this phone may be answering: those with a message sent to that
 * number by that phone within inbound_link_days before $at (the administrator's own messages not counted).
 */
function link_candidates(int $deviceId, string $number, int $at): array
{
    return array_map('intval', array_column(q("SELECT DISTINCT client_id FROM messages WHERE to_number = ? AND device_id = ?
        AND status IN ('sent', 'delivered', 'undelivered') AND client_id > 0 AND sent_at >= ? AND sent_at <= ? ORDER BY client_id",
        [$number, $deviceId, $at - (int) config()['inbound_link_days'] * 86400, $at])->fetchAll(), 'client_id'));
}

/** "+351912345678" → "+35191•••••78", for lists. */
function mask_number(string $n): string
{
    return preg_match('/^\+\d{8,}$/', $n) ? substr($n, 0, 6) . str_repeat('•', strlen($n) - 8) . substr($n, -2) : $n;
}

/**
 * Stores one SMS a phone received and does what it calls for: link it to a client (the last message
 * sent to that number by that phone), opt-out or opt-in, automatic reply, delivery. Returns the row id;
 * a uid already known is ignored (the phone sends again what it was not sure was received).
 */
function store_inbound(array $device, array $in): ?int
{
    $uid = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($in['id'] ?? '')), 0, 64);
    if ($uid === '' || val('SELECT id FROM inbound_messages WHERE uid = ?', [$uid])) {
        return null;
    }
    $cfg = config();
    $now = time();
    $raw = mb_substr(trim((string) ($in['from'] ?? '')), 0, 64);
    [$sender, $isNumber] = inbound_sender($raw, (string) ($in['from_e164'] ?? ''));
    $text = mb_substr((string) ($in['text'] ?? ''), 0, 1600);
    $received = (int) ($in['received_at'] ?? 0);
    // The phone's clock may be a little ahead: never later than now.
    $received = $received > 0 ? min($received, $now) : $now;

    $client = null;
    $reply = null;
    $kind = 'sim';
    $shared = [];
    if ($isNumber) {
        // Only messages that really went out: the person cannot be answering one they never got.
        $reply = row("SELECT * FROM messages WHERE to_number = ? AND device_id = ? AND status IN ('sent', 'delivered', 'undelivered')
                      AND sent_at >= ? ORDER BY sent_at DESC, id DESC LIMIT 1",
            [$sender, $device['id'], $now - (int) $cfg['inbound_link_days'] * 86400]);
        $client = $reply && (int) $reply['client_id'] > 0 ? row('SELECT * FROM clients WHERE id = ?', [$reply['client_id']]) : null;
        $word = keyword_of($text);
        $optOut = in_keywords($word, $cfg['optout_keywords']);
        // A phone shared by clients that both wrote to this number: the reply cannot be told apart. It stays
        // unassigned (the administrator can assign it); a STOP is applied to every one of them, a START to none.
        $shared = link_candidates((int) $device['id'], $sender, $now);
        if (count($shared) > 1) {
            $client = null;
            $kind = $optOut ? 'opt_out' : 'unassigned';
        } elseif ($reply !== null && (int) $reply['client_id'] === 0) {
            // Answering a message sent from the admin page: a reply to the administrator, linked to that
            // message but to no client (nothing is delivered, no opt-out or opt-in applies).
            $kind = 'reply';
        } else {
            $kind = $client === null ? 'unassigned'
                : ($optOut ? 'opt_out' : (in_keywords($word, $cfg['optin_keywords']) ? 'opt_in' : 'reply'));
        }
    }
    q('INSERT INTO inbound_messages (uid, device_id, sim, sender, sender_raw, text, parts, received_at, created_at, kind,
        client_id, in_reply_to, delivery_status, finished_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$uid, $device['id'], (int) ($in['sim'] ?? 0), $sender, $raw, seal($text), max(1, min(10, (int) ($in['parts'] ?? 1))),
            $received, $now, $kind, $client['id'] ?? null, $kind === 'reply' ? $reply['uid'] : null, 'none', null]);
    $id = (int) db()->lastInsertId();

    if ($kind === 'opt_out' && $client === null) {
        foreach ($shared as $clientId) {
            add_opt_out($clientId, $sender, 'keyword', $now);
        }
    }
    if ($client !== null) {
        if ($kind === 'opt_out') {
            add_opt_out((int) $client['id'], $sender, 'keyword', $now);
        } elseif ($kind === 'opt_in') {
            q('DELETE FROM opt_outs WHERE client_id = ? AND number = ?', [$client['id'], $sender]);
        } elseif ($kind === 'reply') {
            auto_reply($client, $device, $sender, $now);
        }
        schedule_delivery($id, $client, $now);
    }
    return $id;
}

/**
 * The client's automatic reply, at most once per number per 24 hours, through the same phone (so it comes
 * from the number the person wrote to), never to a number that opted out. It counts as the client's message.
 */
function auto_reply(array $client, array $device, string $number, int $now): void
{
    $text = trim((string) $client['auto_reply']);
    if ($text === '' || !$client['active'] || opted_out((int) $client['id'], $number)
        || val("SELECT COUNT(*) FROM messages WHERE client_id = ? AND to_number = ? AND origin = 'auto' AND created_at > ?",
            [$client['id'], $number, $now - 86400])) {
        return;
    }
    enqueue((int) $client['id'], $number, $text, '', '', '', 0, 'auto', (int) $device['id']);
}

/** Sets how a linked message reaches its client: pushed (webhook / Kannel URL), pulled, or only on its page. */
function schedule_delivery(int $id, array $client, int $now): void
{
    $push = $client['in_webhook_url'] !== '' || $client['in_kannel_url'] !== '';
    $status = $push ? 'pending' : ((int) $client['in_pull'] ? 'waiting' : 'none');
    q('UPDATE inbound_messages SET delivery_status = ?, attempts = 0, next_attempt_at = ?, last_error = ?, finished_at = ? WHERE id = ?',
        [$status, $push ? $now : null, '', $status === 'none' ? $now : null, $id]);
    if ($status === 'none') {
        erase_if_due($id);
    }
}

/** A client that keeps no text (0 days): the text goes as soon as the message is finished (delivered, given up or page only). */
function erase_if_due(int $id): void
{
    $m = row('SELECT client_id FROM inbound_messages WHERE id = ?', [$id]);
    if ($m !== null && $m['client_id'] !== null && !config()['keep_text'] && text_days((int) $m['client_id']) === 0) {
        q('UPDATE inbound_messages SET text = NULL WHERE id = ? AND finished_at IS NOT NULL', [$id]);
    }
}

/** What a client receives about one incoming message (webhook body and pull API item). */
function inbound_payload(array $m): array
{
    return ['type' => $m['kind'], 'id' => $m['uid'], 'seq' => (int) $m['id'], 'from' => $m['sender'],
        'text' => unseal($m['text']), 'received_at' => iso((int) $m['received_at']), 'parts' => (int) $m['parts'],
        'in_reply_to' => $m['in_reply_to']];
}

/** Pushes the due messages to their clients. Returns how many were delivered. */
function run_inbound(int $limit = 50, ?float $deadline = null): int
{
    $done = 0;
    $now = time();
    foreach (q("SELECT i.*, c.in_webhook_url, c.in_webhook_secret, c.in_kannel_url FROM inbound_messages i
                JOIN clients c ON c.id = i.client_id
                WHERE i.delivery_status IN ('pending', 'retrying') AND i.next_attempt_at <= ? ORDER BY i.id LIMIT " . $limit,
        [$now])->fetchAll() as $m) {
        if ($deadline !== null && $deadline - microtime(true) < 0.5) {
            break;
        }
        $error = push_inbound($m, $deadline);
        $attempts = (int) $m['attempts'] + 1;
        if ($error === null) {
            q("UPDATE inbound_messages SET delivery_status = 'delivered', attempts = ?, last_error = '', next_attempt_at = NULL,
               finished_at = ? WHERE id = ?", [$attempts, $now, $m['id']]);
            erase_if_due((int) $m['id']);
            $done++;
            continue;
        }
        $wait = (INBOUND_RETRY_MINUTES[$attempts - 1] ?? 360) * 60;
        $giveUp = $now + $wait > (int) $m['created_at'] + INBOUND_GIVE_UP;
        q('UPDATE inbound_messages SET delivery_status = ?, attempts = ?, last_error = ?, next_attempt_at = ?, finished_at = ? WHERE id = ?',
            [$giveUp ? 'failed' : 'retrying', $attempts, mb_substr($error, 0, 255), $giveUp ? null : $now + $wait,
                $giveUp ? $now : null, $m['id']]);
        if ($giveUp) {
            erase_if_due((int) $m['id']);
        }
    }
    return $done;
}

/** One delivery attempt to the client's webhook and/or Kannel-style URL. Null = done. */
function push_inbound(array $m, ?float $deadline = null): ?string
{
    if ($m['in_webhook_url'] !== '') {
        $body = json_encode(inbound_payload($m), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts = (string) time();
        $headers = ['X-Smsbridge-Timestamp: ' . $ts];
        if ($m['in_webhook_secret'] !== '') {
            $headers[] = 'X-Smsbridge-Signature: sha256=' . hash_hmac('sha256', $ts . '.' . $body, $m['in_webhook_secret']);
        }
        if (($error = http_call('POST', $m['in_webhook_url'], $body, $headers, $ignored, $deadline)) !== null) {
            return 'webhook: ' . $error;
        }
    }
    if ($m['in_kannel_url'] !== '') {
        $text = (string) unseal($m['text']);
        $words = preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        $url = strtr($m['in_kannel_url'], [
            '%%' => '%',
            '%p' => rawurlencode($m['sender']),
            '%P' => '',
            '%b' => rawurlencode($text),
            '%a' => rawurlencode(implode(' ', $words)),
            '%k' => rawurlencode($words[0] ?? ''),
            '%t' => rawurlencode(date('Y-m-d H:i:s', (int) $m['received_at'])),
            '%T' => (string) $m['received_at'],
            '%I' => $m['uid'],
            '%i' => $m['uid'],
            '%y' => $m['kind'],
        ]);
        if (($error = http_call('GET', $url, null, [], $ignored, $deadline)) !== null) {
            return 'Kannel URL: ' . $error;
        }
    }
    return null;
}

// --- Phone ---------------------------------------------------------------------------------

/** POST /device/v1/inbound: up to 50 SMS the phone received. Answers the ids it now has. */
function device_inbound(): void
{
    $d = device_auth();
    if ($d === null) {
        return;
    }
    q('UPDATE devices SET last_seen_at = ? WHERE id = ?', [time(), $d['id']]);
    $list = json_body()['messages'] ?? [];
    if (!is_array($list) || count($list) > 50) {
        json_response(400, ['error' => 'messages: a list of at most 50']);
        return;
    }
    if (!(int) $d['inbound']) {
        // Forwarding is switched off for this phone in the admin: the messages are not kept.
        $ids = array_values(array_filter(array_map(fn($in) => is_array($in) ? (string) ($in['id'] ?? '') : '', $list)));
        json_response(200, ['accepted' => $ids, 'inbound' => false]);
        return;
    }
    $limit = (int) config()['inbound_per_minute'];
    $recent = (int) val('SELECT COUNT(*) FROM inbound_messages WHERE device_id = ? AND created_at > ?', [$d['id'], time() - 60]);
    $accepted = [];
    foreach ($list as $in) {
        if (!is_array($in)) {
            continue;
        }
        $uid = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($in['id'] ?? '')), 0, 64);
        if ($uid === '') {
            continue;
        }
        if (!val('SELECT id FROM inbound_messages WHERE uid = ?', [$uid])) {
            if ($limit > 0 && $recent >= $limit) {
                // Too many at once (a flood to the SIM): the phone keeps the rest and tries again later.
                header('Retry-After: 60');
                json_response(429, ['error' => 'too many incoming messages', 'retry_after' => 60, 'accepted' => $accepted]);
                return;
            }
            store_inbound($d, $in);
            $recent++;
        }
        $accepted[] = $uid;
    }
    json_response(200, ['accepted' => $accepted, 'inbound' => (bool) $d['inbound']]);
}

// --- Client pull API ---------------------------------------------------------------------------

/** GET /api/v1/inbound?after=<seq>&limit=<n>: the client's incoming messages after that one, oldest first. */
function api_inbound(): void
{
    $client = basic_client();
    if ($client === null) {
        header('WWW-Authenticate: Basic realm="lmg-smsbridge"');
        json_response(401, ['error' => 'authentication required']);
        return;
    }
    $after = max(0, (int) ($_GET['after'] ?? 0));
    $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
    $rows = q("SELECT * FROM inbound_messages WHERE client_id = ? AND kind IN ('reply', 'opt_out', 'opt_in') AND id > ?
               ORDER BY id LIMIT " . $limit, [$client['id'], $after])->fetchAll();
    $items = array_map('SmsBridge\inbound_payload', $rows);
    json_response(200, ['messages' => $items, 'next_after' => $rows ? (int) end($rows)['id'] : $after]);
}

/** POST /api/v1/inbound/ack {"ids": [...]}: the client confirms it has these messages. */
function api_inbound_ack(): void
{
    $client = basic_client();
    if ($client === null) {
        header('WWW-Authenticate: Basic realm="lmg-smsbridge"');
        json_response(401, ['error' => 'authentication required']);
        return;
    }
    $ids = json_body()['ids'] ?? [];
    if (!is_array($ids) || count($ids) > 500) {
        json_response(400, ['error' => 'ids: a list of at most 500']);
        return;
    }
    $now = time();
    $n = 0;
    foreach ($ids as $uid) {
        $m = row("SELECT * FROM inbound_messages WHERE uid = ? AND client_id = ?", [(string) $uid, $client['id']]);
        if ($m !== null && $m['delivery_status'] === 'waiting') {
            q("UPDATE inbound_messages SET delivery_status = 'delivered', finished_at = ? WHERE id = ?", [$now, $m['id']]);
            erase_if_due((int) $m['id']);
            $n++;
        }
    }
    json_response(200, ['acknowledged' => $n]);
}

// --- Retention -------------------------------------------------------------------------------

/** Erases incoming text and rows when their time is up (run by cron). */
function purge_inbound(): void
{
    $cfg = config();
    $now = time();
    // Text of linked messages: the client's own number of days, counted from when it arrived.
    foreach (q('SELECT id FROM clients')->fetchAll() as $c) {
        $days = text_days((int) $c['id']);
        if (!$cfg['keep_text'] && $days >= 0) {
            q('UPDATE inbound_messages SET text = NULL WHERE text IS NOT NULL AND client_id = ? AND finished_at IS NOT NULL AND received_at < ?',
                [$c['id'], $now - $days * 86400]);
        }
        if (($cutoff = row_cutoff((int) $c['id'], $now)) !== null) {
            q('DELETE FROM inbound_messages WHERE client_id = ? AND created_at < ?', [$c['id'], $cutoff]);
        }
    }
    // Unassigned messages may be personal ones that have nothing to do with any client.
    q("DELETE FROM inbound_messages WHERE kind = 'unassigned' AND created_at < ?", [$now - (int) $cfg['inbound_unassigned_days'] * 86400]);
    // Without a client (or of a deleted one): retention_days.
    q('DELETE FROM inbound_messages WHERE (client_id IS NULL OR client_id NOT IN (SELECT id FROM clients)) AND created_at < ?',
        [$now - (int) $cfg['retention_days'] * 86400]);
    // The SIM's own messages: the last 20 per phone.
    foreach (q("SELECT device_id FROM inbound_messages WHERE kind = 'sim' GROUP BY device_id HAVING COUNT(*) > 20")->fetchAll() as $r) {
        $keep = (int) val("SELECT id FROM inbound_messages WHERE kind = 'sim' AND device_id = ? ORDER BY id DESC LIMIT 1 OFFSET 19",
            [$r['device_id']]);
        q("DELETE FROM inbound_messages WHERE kind = 'sim' AND device_id = ? AND id < ?", [$r['device_id'], $keep]);
    }
}

/** A reply to a message sent from the admin page: linked to that message, to no client. */
function admin_reply(array $m): bool
{
    return $m['kind'] === 'reply' && $m['client_id'] === null;
}

/**
 * Gives an unassigned message, or a reply to the administrator, to a client, as if it had been linked
 * when it arrived (admin action).
 */
function assign_inbound(int $id, int $clientId): bool
{
    $m = row("SELECT * FROM inbound_messages WHERE id = ? AND (kind = 'unassigned' OR (kind = 'reply' AND client_id IS NULL))", [$id]);
    $c = row('SELECT * FROM clients WHERE id = ?', [$clientId]);
    if ($m === null || $c === null) {
        return false;
    }
    q("UPDATE inbound_messages SET kind = 'reply', client_id = ? WHERE id = ?", [$clientId, $id]);
    schedule_delivery($id, $c, time());
    return true;
}
