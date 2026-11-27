<?php
// lg-smsbridge — message queue, leases to phones and status callbacks.

declare(strict_types=1);

namespace SmsBridge;

const FINAL_STATES = ['sent', 'delivered', 'undelivered', 'failed', 'expired'];

// Kannel delivery report types.
const DLR_TYPE = ['delivered' => 1, 'undelivered' => 2, 'sent' => 8, 'failed' => 16, 'expired' => 16];

/** Queues one message. Returns its public id. */
function enqueue(int $clientId, string $to, string $text, string $sender, string $callbackKind,
                 string $callbackUrl, int $dlrMask): string
{
    $uid = random_id();
    q('INSERT INTO messages (uid, client_id, to_number, sender, text, parts, status, callback_kind,
        callback_url, dlr_mask, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$uid, $clientId, $to, mb_substr($sender, 0, 32), $text, sms_parts($text), 'queued',
            $callbackKind, $callbackUrl, $dlrMask, time()]);
    return $uid;
}

/** Returns leases that ran out to the queue, and expires messages that waited longer than their client allows. */
function housekeeping(): void
{
    $cfg = config();
    $now = time();
    foreach (q("SELECT * FROM messages WHERE status = 'leased' AND lease_until < ?", [$now])->fetchAll() as $m) {
        if ((int) $m['attempts'] >= $cfg['max_attempts']) {
            set_status($m, 'failed', 'no report from the phone');
        } else {
            q("UPDATE messages SET status = 'queued', device_id = NULL, lease_until = NULL
               WHERE id = ? AND status = 'leased'", [$m['id']]);
        }
    }
    foreach (q("SELECT m.* FROM messages m JOIN clients c ON c.id = m.client_id
                WHERE m.status = 'queued' AND c.ttl_seconds > 0 AND m.created_at < ? - c.ttl_seconds",
        [$now])->fetchAll() as $m) {
        set_status($m, 'expired', 'not sent within the time allowed for this client');
    }
}

// --- Usage limits (clients and phones) ------------------------------------------------------

const LIMIT_WINDOWS = ['limit_hour' => 3600, 'limit_day' => 86400, 'limit_week' => 604800, 'limit_month' => 2592000];

/** Messages that count towards a limit: handed to a phone, sent or delivered (failures do not count). */
const COUNTED_STATES = "('leased', 'sent', 'delivered', 'undelivered')";

/**
 * SMS used in each window by a client ($col = client_id) or a phone ($col = device_id).
 * Limits count SMS parts: a message split in 3 parts counts as 3, as the operator counts it.
 */
function usage(string $col, int $id): array
{
    $now = time();
    $out = [];
    foreach (LIMIT_WINDOWS as $field => $secs) {
        $out[$field] = (int) val("SELECT COALESCE(SUM(parts), 0) FROM messages WHERE $col = ? AND taken_at > ? AND status IN "
            . COUNTED_STATES, [$id, $now - $secs]);
    }
    return $out;
}

/**
 * Seconds until a client or phone may take a message of $parts SMS (0 = now).
 * A message larger than a limit goes when nothing else is counted in that window, so it is never stuck.
 */
function limit_wait(string $col, array $who, ?int $lastTaken, int $now, int $parts = 1): int
{
    $wait = 0;
    $interval = (int) $who['min_interval'];
    if ($interval > 0 && $lastTaken !== null) {
        $wait = $lastTaken + $interval - $now;
    }
    foreach (LIMIT_WINDOWS as $field => $secs) {
        $limit = (int) $who[$field];
        if ($limit <= 0) {
            continue;
        }
        $rows = q("SELECT taken_at, parts FROM messages WHERE $col = ? AND taken_at > ? AND status IN " . COUNTED_STATES
            . ' ORDER BY taken_at', [$who['id'], $now - $secs])->fetchAll();
        $used = array_sum(array_map(fn($r) => (int) $r['parts'], $rows));
        if ($used === 0 || $used + $parts <= $limit) {
            continue;
        }
        // Wait until enough of the oldest messages leave the window for this one to fit.
        foreach ($rows as $r) {
            $used -= (int) $r['parts'];
            if ($used === 0 || $used + $parts <= $limit) {
                $wait = max($wait, (int) $r['taken_at'] + $secs - $now + 1);
                break;
            }
        }
    }
    return max(0, $wait, window_wait((string) $who['window_start'], (string) $who['window_end'], $now));
}

/** Seconds until the sending window opens (0 = open or no window). Times "HH:MM", server time zone. */
function window_wait(string $start, string $end, int $now): int
{
    if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end) || $start === $end) {
        return 0;
    }
    $cur = date('H:i', $now);
    $inside = $start < $end ? ($cur >= $start && $cur < $end) : ($cur >= $start || $cur < $end);
    if ($inside) {
        return 0;
    }
    $open = strtotime(date('Y-m-d', $now) . " $start:00");
    if ($open <= $now) {
        $open = strtotime('+1 day', $open);
    }
    return $open - $now;
}

/**
 * Gives a phone the oldest message it may send now, within its own limits and its client's.
 * Messages of clients over their limits stay queued. Returns [message|null, retry_after seconds].
 */
function lease_next(array $device): array
{
    $cfg = config();
    housekeeping();
    $now = time();

    $wait = limit_wait('device_id', $device, $device['last_lease_at'] === null ? null : (int) $device['last_lease_at'], $now);
    if ($wait > 0) {
        // Ask again within a minute at most, so a raised limit takes effect soon.
        return [null, min($wait, 60)];
    }

    $clients = [];
    $soonest = null;
    foreach (q("SELECT * FROM clients WHERE active = 1 AND id IN (SELECT client_id FROM messages WHERE status = 'queued')")
                 ->fetchAll() as $c) {
        $w = limit_wait('client_id', $c, $c['last_taken_at'] === null ? null : (int) $c['last_taken_at'], $now);
        if ($w === 0) {
            $clients[(int) $c['id']] = $c;
        } else {
            $soonest = $soonest === null ? $w : min($soonest, $w);
        }
    }

    // Oldest message first; each client's messages go in order. A message that does not fit its
    // client's limits holds back that client; one that does not fit the phone's limits makes the phone wait.
    while ($clients) {
        $m = row("SELECT * FROM messages WHERE status = 'queued' AND client_id IN (" . implode(',', array_keys($clients))
            . ') ORDER BY id LIMIT 1');
        if ($m === null) {
            break;
        }
        $parts = (int) $m['parts'];
        $c = $clients[(int) $m['client_id']];
        $w = limit_wait('client_id', $c, $c['last_taken_at'] === null ? null : (int) $c['last_taken_at'], $now, $parts);
        if ($w > 0) {
            unset($clients[(int) $m['client_id']]);
            $soonest = $soonest === null ? $w : min($soonest, $w);
            continue;
        }
        $w = limit_wait('device_id', $device, $device['last_lease_at'] === null ? null : (int) $device['last_lease_at'], $now, $parts);
        if ($w > 0) {
            return [null, min($w, 60)];
        }
        $taken = q("UPDATE messages SET status = 'leased', device_id = ?, lease_until = ?, taken_at = ?,
                    attempts = attempts + 1 WHERE id = ? AND status = 'queued'",
            [$device['id'], $now + $cfg['lease_seconds'], $now, $m['id']])->rowCount();
        if ($taken === 1) {
            q('UPDATE devices SET last_lease_at = ? WHERE id = ?', [$now, $device['id']]);
            q('UPDATE clients SET last_taken_at = ? WHERE id = ?', [$now, $m['client_id']]);
            return [['id' => $m['uid'], 'to' => $m['to_number'], 'text' => $m['text']], 0];
        }
    }
    return [null, min($soonest ?? $cfg['poll_seconds'], $cfg['poll_seconds'])];
}

/** A phone reports what happened to a message it took. Returns an error text or null. */
function device_report(array $device, string $uid, string $status, string $error): ?string
{
    $m = row('SELECT * FROM messages WHERE uid = ? AND device_id = ?', [$uid, $device['id']]);
    if ($m === null) {
        return 'unknown message';
    }
    $allowed = [
        'leased' => ['sent', 'failed', 'delivered', 'undelivered'],
        'sent' => ['delivered', 'undelivered'],
        // A late report after the lease ran out: the phone did act on it.
        'queued' => ['sent', 'failed'],
    ];
    if ($m['status'] === $status) {
        return null; // repeated report
    }
    if (!in_array($status, $allowed[$m['status']] ?? [], true)) {
        return "cannot go from {$m['status']} to {$status}";
    }
    if (in_array($status, ['delivered', 'undelivered'], true) && $m['sent_at'] === null) {
        set_status($m, 'sent', '');
        $m = row('SELECT * FROM messages WHERE id = ?', [$m['id']]);
    }
    set_status($m, $status, $error);
    return null;
}

function set_status(array $m, string $status, string $error): void
{
    $now = time();
    $fields = ['status = ?', 'error = ?', 'lease_until = NULL'];
    $params = [$status, mb_substr($error, 0, 255)];
    if ($status === 'sent') {
        $fields[] = 'sent_at = ?';
        $params[] = $now;
    }
    if ($status === 'delivered') {
        $fields[] = 'delivered_at = ?';
        $params[] = $now;
    }
    if (in_array($status, FINAL_STATES, true)) {
        $fields[] = 'finished_at = COALESCE(finished_at, ?)';
        $params[] = $now;
        if (!config()['keep_text']) {
            $fields[] = 'text = NULL';
        }
    }
    $params[] = $m['id'];
    q('UPDATE messages SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);
    queue_callback($m, $status, $error, $now);
}

function queue_callback(array $m, string $status, string $error, int $now): void
{
    if ($m['callback_url'] === '') {
        return;
    }
    if ($m['callback_kind'] === 'kannel') {
        $type = DLR_TYPE[$status] ?? 0;
        if ($type === 0 || ((int) $m['dlr_mask'] & $type) === 0) {
            return;
        }
        $url = strtr($m['callback_url'], [
            '%%' => '%',
            '%d' => (string) $type,
            '%p' => rawurlencode($m['to_number']),
            '%P' => rawurlencode($m['sender']),
            '%t' => rawurlencode(date('Y-m-d H:i:s', $now)),
            '%T' => (string) $now,
            '%A' => rawurlencode($error !== '' ? $error : 'OK'),
            '%I' => $m['uid'],
            '%i' => $m['uid'],
        ]);
        q('INSERT INTO callbacks (message_id, method, url, body, next_at) VALUES (?, ?, ?, NULL, ?)',
            [$m['id'], 'GET', $url, $now]);
    } else {
        $body = json_encode(['id' => $m['uid'], 'to' => $m['to_number'], 'status' => $status,
            'error' => $error, 'at' => iso($now)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        q('INSERT INTO callbacks (message_id, method, url, body, next_at) VALUES (?, ?, ?, ?, ?)',
            [$m['id'], 'POST', $m['callback_url'], $body, $now]);
    }
}

/** Calls the due status callbacks. Retries 10 times, from 30 s up to about 4 hours apart. */
function run_callbacks(int $limit = 50): int
{
    $done = 0;
    $now = time();
    foreach (q('SELECT * FROM callbacks WHERE done = 0 AND next_at <= ? ORDER BY id LIMIT ' . $limit,
        [$now])->fetchAll() as $cb) {
        $error = http_call($cb['method'], $cb['url'], $cb['body']);
        $attempts = (int) $cb['attempts'] + 1;
        if ($error === null) {
            q('UPDATE callbacks SET done = 1, attempts = ?, last_error = ? WHERE id = ?', [$attempts, '', $cb['id']]);
            $done++;
        } else {
            $giveUp = $attempts >= 10;
            q('UPDATE callbacks SET done = ?, attempts = ?, next_at = ?, last_error = ? WHERE id = ?',
                [$giveUp ? 2 : 0, $attempts, $now + 30 * (2 ** ($attempts - 1)), mb_substr($error, 0, 255), $cb['id']]);
        }
    }
    return $done;
}

/** Returns null on a 2xx answer, else the error. */
function http_call(string $method, string $url, ?string $body): ?string
{
    if (!preg_match('#^https?://#i', $url)) {
        return 'invalid URL';
    }
    $ch = curl_init($url);
    $timeout = config()['callback_timeout'];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'lg-smsbridge/' . VERSION,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($code >= 200 && $code < 300) {
        return null;
    }
    return $err !== '' ? $err : "HTTP $code";
}

/** Erases old data (run by cron). */
function purge(): void
{
    $cfg = config();
    $cutoff = time() - $cfg['retention_days'] * 86400;
    q('DELETE FROM callbacks WHERE message_id IN (SELECT id FROM messages WHERE created_at < ?)', [$cutoff]);
    q('DELETE FROM messages WHERE created_at < ?', [$cutoff]);
    q('DELETE FROM pairing_codes WHERE expires_at < ?', [time()]);
    q('DELETE FROM auth_failures WHERE at < ?', [time() - 86400]);
}
