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

/** Returns leases that ran out to the queue, and expires messages nobody took. */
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
    foreach (q("SELECT * FROM messages WHERE status = 'queued' AND created_at < ?",
        [$now - $cfg['message_ttl_seconds']])->fetchAll() as $m) {
        set_status($m, 'expired', 'no phone took the message in time');
    }
}

/**
 * Gives the next message to a phone, within its sending limits.
 * Returns [message|null, retry_after seconds].
 */
function lease_next(array $device): array
{
    $cfg = config();
    housekeeping();
    $now = time();

    $wait = 0;
    if ($device['last_lease_at'] !== null) {
        $wait = (int) $device['last_lease_at'] + $cfg['min_interval_seconds'] - $now;
    }
    $sentToday = (int) val('SELECT COUNT(*) FROM messages WHERE device_id = ? AND sent_at > ?',
        [$device['id'], $now - 86400]);
    if ($sentToday >= $cfg['daily_cap']) {
        $oldest = (int) val('SELECT MIN(sent_at) FROM messages WHERE device_id = ? AND sent_at > ?',
            [$device['id'], $now - 86400]);
        $wait = max($wait, $oldest + 86400 - $now, 60);
    }
    if ($wait > 0) {
        return [null, min($wait, 3600)];
    }

    for ($try = 0; $try < 5; $try++) {
        $m = row("SELECT * FROM messages WHERE status = 'queued' ORDER BY id LIMIT 1");
        if ($m === null) {
            return [null, $cfg['poll_seconds']];
        }
        $taken = q("UPDATE messages SET status = 'leased', device_id = ?, lease_until = ?,
                    attempts = attempts + 1 WHERE id = ? AND status = 'queued'",
            [$device['id'], $now + $cfg['lease_seconds'], $m['id']])->rowCount();
        if ($taken === 1) {
            q('UPDATE devices SET last_lease_at = ? WHERE id = ?', [$now, $device['id']]);
            return [['id' => $m['uid'], 'to' => $m['to_number'], 'text' => $m['text']], 0];
        }
    }
    return [null, 1];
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
}
