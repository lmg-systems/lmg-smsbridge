<?php
// lmg-smsbridge — message queue, leases to phones and status callbacks.

declare(strict_types=1);

namespace SmsBridge;

const FINAL_STATES = ['sent', 'delivered', 'undelivered', 'failed', 'expired'];

// Error of a message failed because its phone went silent after taking it, for a client that does not resend.
const UNCERTAIN_ERROR = 'the phone took it and went silent; not sent again, to avoid a duplicate (it may have gone out)';

// Error of a queued message whose recipient opted out of its client's messages before it went.
const APP_STOPPED_ERROR = 'the app stopped while sending it; it may have gone out';
const OPTED_OUT_ERROR = 'recipient opted out (sent STOP); not sent';

// Kannel delivery report types.
const DLR_TYPE = ['delivered' => 1, 'undelivered' => 2, 'sent' => 8, 'failed' => 16, 'expired' => 16];

/**
 * Queues one message. Returns its public id. Client 0 = sent from the admin page with no client;
 * $origin 'admin' marks any message sent from the admin page; $pinDevice sends it only through that phone.
 */
function enqueue(int $clientId, string $to, string $text, string $sender, string $callbackKind,
                 string $callbackUrl, int $dlrMask, string $origin = '', ?int $pinDevice = null): string
{
    $uid = random_id();
    q('INSERT INTO messages (uid, client_id, to_number, sender, text, parts, status, callback_kind,
        callback_url, dlr_mask, created_at, origin, pin_device_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$uid, $clientId, $to, mb_substr($sender, 0, 32), seal($text), sms_parts($text), 'queued',
            $callbackKind, $callbackUrl, $dlrMask, time(), $origin, $pinDevice]);
    return $uid;
}

/**
 * Refusal when $adding more messages would put the client over max_queued_per_client waiting messages (so a
 * client, or someone with its password, cannot fill the queue faster than the phones send). Null = room.
 */
function queue_full_error(int $clientId, int $adding): ?string
{
    $max = (int) config()['max_queued_per_client'];
    if ($max <= 0) {
        return null;
    }
    $waiting = (int) val("SELECT COUNT(*) FROM messages WHERE client_id = ? AND status = 'queued'", [$clientId]);
    return $waiting + $adding > $max
        ? "Too many messages waiting: $waiting queued for this client, at most $max; nothing was queued, try again later" : null;
}

/**
 * Leases that ran out: the phone took the message and has not reported, so it may have sent it. The message
 * becomes "uncertain" and waits uncertain_seconds for that phone (a late report settles it; if the phone asks
 * for a message instead, it never had it — see lease_next). Then the client's choice: queued again (a
 * duplicate is possible) or failed. Also expires messages that waited longer than their client allows.
 */
function housekeeping(): void
{
    $cfg = config();
    $now = time();
    q("UPDATE messages SET status = 'uncertain', error = '', lease_until = ? WHERE status = 'leased' AND lease_until < ?",
        [$now + (int) $cfg['uncertain_seconds'], $now]);
    foreach (q("SELECT m.*, c.resend_uncertain FROM messages m LEFT JOIN clients c ON c.id = m.client_id
                WHERE m.status = 'uncertain' AND m.lease_until < ?", [$now])->fetchAll() as $m) {
        if ($m['resend_uncertain'] !== null && !(int) $m['resend_uncertain']) {
            set_status($m, 'failed', UNCERTAIN_ERROR);
        } elseif ((int) $m['attempts'] >= $cfg['max_attempts']) {
            set_status($m, 'failed', 'no report from the phone');
        } else {
            q("UPDATE messages SET status = 'queued', device_id = NULL, lease_until = NULL, error = ''
               WHERE id = ? AND status = 'uncertain'", [$m['id']]);
        }
    }
    foreach (q("SELECT m.* FROM messages m JOIN clients c ON c.id = m.client_id
                WHERE m.status = 'queued' AND c.ttl_seconds > 0 AND m.created_at < ? - c.ttl_seconds",
        [$now])->fetchAll() as $m) {
        set_status($m, 'expired', 'not sent within the time allowed for this client');
    }
    // Messages sent from the admin page without a client expire after the default lifetime.
    if (($ttl = (int) $cfg['message_ttl_seconds']) > 0) {
        foreach (q("SELECT * FROM messages WHERE status = 'queued' AND client_id = 0 AND created_at < ?", [$now - $ttl])
                     ->fetchAll() as $m) {
            set_status($m, 'expired', 'not sent within the time allowed');
        }
    }
}

// --- Usage limits (clients and phones) ------------------------------------------------------

const LIMIT_WINDOWS = ['limit_hour' => 3600, 'limit_day' => 86400, 'limit_week' => 604800, 'limit_month' => 2592000];

/** Messages that count towards a limit: handed to a phone, sent or delivered (failures do not count). */
const COUNTED_STATES = "('leased', 'uncertain', 'sent', 'delivered', 'undelivered')";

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

// --- Which phone sends which message ---------------------------------------------------------

/** Ids linked to a client ($col = client_id → phone ids) or to a phone ($col = device_id → client ids). */
function linked_ids(string $col, int $id): array
{
    $other = $col === 'client_id' ? 'device_id' : 'client_id';
    return array_map('intval', q("SELECT $other FROM client_devices WHERE $col = ?", [$id])->fetchAll(\PDO::FETCH_COLUMN));
}

/** Both sides must allow it: a restricted phone serves only its clients; a restricted client uses only its phones. */
function may_send(array $client, array $device): bool
{
    if (!$client['phones_restricted'] && !$device['clients_restricted']) {
        return true;
    }
    $linked = (bool) val('SELECT COUNT(*) FROM client_devices WHERE client_id = ? AND device_id = ?', [$client['id'], $device['id']]);
    return (!$client['phones_restricted'] || $linked) && (!$device['clients_restricted'] || $linked);
}

/** Phones that accept a client: open to all clients, or with this client ticked (as the client page lists them when it loads). */
function accepting_phones(int $clientId): array
{
    return q("SELECT * FROM devices WHERE clients_restricted = 0 OR id IN (SELECT device_id FROM client_devices WHERE client_id = ?)
              ORDER BY LOWER(CASE WHEN alias <> '' THEN alias ELSE name END), id", [$clientId])->fetchAll();
}

/** "first" (whoever asks first) or "balanced" (the phone with the lowest share of recent SMS, by weight). */
function distribution_mode(): string
{
    return setting('distribution') === 'balanced' ? 'balanced' : 'first';
}

/** SMS sent in the last 24 hours per unit of weight: lower = more deserving of the next message. */
function phone_share(array $d): float
{
    return usage('device_id', (int) $d['id'])['limit_day'] / max(1, (int) $d['weight']);
}

/**
 * In balanced mode, the phone asking gives way when another phone of the same role, online right now,
 * allowed to send this message and within its limits, has a lower share. A message is never held back
 * longer than YIELD_MAX_SECONDS: after that, whoever asks takes it.
 */
const YIELD_MAX_SECONDS = 20;

function should_yield(array $device, array $client, array $m, int $now): bool
{
    if (distribution_mode() !== 'balanced' || $now - (int) $m['created_at'] > YIELD_MAX_SECONDS) {
        return false;
    }
    $mine = phone_share($device);
    $online = $now - max(15, 3 * (int) config()['poll_seconds']);
    foreach (q('SELECT * FROM devices WHERE active = 1 AND id <> ? AND priority = ? AND last_seen_at >= ?',
        [$device['id'], $device['priority'], $online])->fetchAll() as $other) {
        if (!may_send($client, $other)) {
            continue;
        }
        $last = $other['last_lease_at'] === null ? null : (int) $other['last_lease_at'];
        if (limit_wait('device_id', $other, $last, $now, (int) $m['parts']) > 0) {
            continue;
        }
        $theirs = phone_share($other);
        if ($theirs < $mine || ($theirs == $mine && (int) ($other['last_lease_at'] ?? 0) < (int) ($device['last_lease_at'] ?? 0))) {
            return true;
        }
    }
    return false;
}

/**
 * Gives a phone the oldest message it may send now: its client must allow this phone and the phone this
 * client; the message must fit the client's and the phone's limits; a backup phone only takes messages
 * that waited its backup delay; in balanced mode a phone may give way to a more deserving one.
 * Messages that cannot go now stay queued. Returns [message|null, retry_after seconds].
 */
function lease_next(array $device): array
{
    $cfg = config();
    housekeeping();
    $now = time();
    $poll = (int) $cfg['poll_seconds'];

    // A phone asks for a message only after reporting the one it had (docs/protocol.md §3): one still
    // leased to it, or uncertain, never reached it (the answer was lost). Back to the queue; not an attempt.
    // Not one the phone itself reported as uncertain (the app stopped while sending it): that one waits.
    q("UPDATE messages SET status = 'queued', device_id = NULL, lease_until = NULL,
       attempts = CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END
       WHERE device_id = ? AND (status = 'leased' OR (status = 'uncertain' AND error = ''))", [$device['id']]);

    $wait = limit_wait('device_id', $device, $device['last_lease_at'] === null ? null : (int) $device['last_lease_at'], $now);
    if ($wait > 0) {
        // Ask again within a minute at most, so a raised limit takes effect soon.
        return [null, min($wait, 60)];
    }

    // Messages sent from the admin page without a client go first: no client limits or links; one pinned
    // to a phone goes only through it (and does not wait as a backup phone would).
    $a = row("SELECT * FROM messages WHERE status = 'queued' AND client_id = 0 AND (pin_device_id IS NULL OR pin_device_id = ?)
              ORDER BY id LIMIT 1", [$device['id']]);
    if ($a !== null) {
        $w = limit_wait('device_id', $device, $device['last_lease_at'] === null ? null : (int) $device['last_lease_at'], $now, (int) $a['parts']);
        if ($w > 0) {
            return [null, min($w, 60)];
        }
        $left = $a['pin_device_id'] === null && (int) $device['priority'] === 2
            ? (int) $a['created_at'] + (int) $device['backup_delay'] - $now : 0;
        if ($left <= 0) {
            $taken = q("UPDATE messages SET status = 'leased', device_id = ?, lease_until = ?, taken_at = ?,
                        attempts = attempts + 1 WHERE id = ? AND status = 'queued'",
                [$device['id'], $now + $cfg['lease_seconds'], $now, $a['id']])->rowCount();
            if ($taken === 1) {
                q('UPDATE devices SET last_lease_at = ? WHERE id = ?', [$now, $device['id']]);
                return [['id' => $a['uid'], 'to' => $a['to_number'], 'text' => unseal($a['text'])], 0];
            }
        }
    }

    $clients = [];
    $soonest = null;
    foreach (q("SELECT * FROM clients WHERE active = 1 AND id IN (SELECT client_id FROM messages WHERE status = 'queued')")
                 ->fetchAll() as $c) {
        if (!may_send($c, $device)) {
            continue;
        }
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
        // The number opted out after this message was accepted: it does not go.
        if (opted_out((int) $m['client_id'], $m['to_number'])) {
            cancel_queued($m, OPTED_OUT_ERROR);
            continue;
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
        if ((int) $device['priority'] === 2) {
            // Backup phone: the oldest message it could send has not waited long enough; newer ones even less.
            $left = (int) $m['created_at'] + (int) $device['backup_delay'] - $now;
            if ($left > 0) {
                return [null, min($left, $poll)];
            }
        }
        if (should_yield($device, $c, $m, $now)) {
            return [null, 2];
        }
        $taken = q("UPDATE messages SET status = 'leased', device_id = ?, lease_until = ?, taken_at = ?,
                    attempts = attempts + 1 WHERE id = ? AND status = 'queued'",
            [$device['id'], $now + $cfg['lease_seconds'], $now, $m['id']])->rowCount();
        if ($taken === 1) {
            q('UPDATE devices SET last_lease_at = ? WHERE id = ?', [$now, $device['id']]);
            q('UPDATE clients SET last_taken_at = ? WHERE id = ?', [$now, $m['client_id']]);
            return [['id' => $m['uid'], 'to' => $m['to_number'], 'text' => unseal($m['text'])], 0];
        }
    }
    return [null, min($soonest ?? $poll, $poll)];
}

/** Clients that no phone may serve (restricted both ways without a common link, or only to inactive phones). */
function stranded_clients(): array
{
    $devices = q('SELECT * FROM devices WHERE active = 1')->fetchAll();
    $out = [];
    foreach (q('SELECT * FROM clients WHERE active = 1')->fetchAll() as $c) {
        $ok = false;
        foreach ($devices as $d) {
            if (may_send($c, $d)) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            $out[(int) $c['id']] = true;
        }
    }
    return $out;
}

/** Fails a message still queued (it never reaches a phone). False when a phone took it in the meantime. */
function cancel_queued(array $m, string $error): bool
{
    if (q("UPDATE messages SET status = 'failed' WHERE id = ? AND status = 'queued'", [$m['id']])->rowCount() !== 1) {
        return false;
    }
    set_status($m, 'failed', $error);
    return true;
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
        // A late report from the phone that went silent: what it says is what happened.
        'uncertain' => ['sent', 'failed', 'delivered', 'undelivered'],
        'sent' => ['delivered', 'undelivered'],
        // A late report after the lease ran out: the phone did act on it.
        'queued' => ['sent', 'failed'],
    ];
    if ($status === 'uncertain') {
        // The app stopped while sending it (killed, phone restarted): it may have gone out. Wait for
        // uncertain_seconds like a lease that ran out, then the client's choice (see housekeeping).
        if (!in_array($m['status'], ['leased', 'uncertain'], true)) {
            return $m['status'] === 'queued' ? "cannot go from queued to uncertain" : null;
        }
        q("UPDATE messages SET lease_until = CASE WHEN status = 'leased' THEN ? ELSE lease_until END,
           status = 'uncertain', error = ? WHERE id = ?",
            [time() + (int) config()['uncertain_seconds'], APP_STOPPED_ERROR, $m['id']]);
        return null;
    }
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
        // A client that keeps no text (0 days) has it erased as soon as the message is final.
        if (!config()['keep_text'] && text_days((int) $m['client_id']) === 0) {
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

/**
 * What needs the administrator: [check => problem or null] for the cron, the phones, the queue and the
 * encryption key. Shown on the dashboard; /health answers 503 when any is a problem.
 */
function health_checks(): array
{
    $cfg = config();
    $now = time();
    $cron = setting('cron_at');
    $online = (int) val('SELECT COUNT(*) FROM devices WHERE active = 1 AND paused = 0 AND last_seen_at >= ?',
        [$now - max(60, 6 * (int) $cfg['poll_seconds'])]);
    // Waiting messages of active clients (and the admin's): those of a suspended client wait on purpose.
    $oldest = val("SELECT MIN(m.created_at) FROM messages m LEFT JOIN clients c ON c.id = m.client_id
                   WHERE m.status = 'queued' AND (m.client_id = 0 OR c.active = 1)");
    $cronLate = (int) $cfg['alert_cron_minutes'] * 60;
    $queueLate = (int) $cfg['alert_queue_minutes'] * 60;
    return [
        'cron' => $cron === null ? 'The cron has never run: without it, old data is never deleted (see README, Cron).'
            : ($now - (int) $cron > $cronLate ? 'The cron has not run for ' . intdiv($now - (int) $cron, 60) . ' min.' : null),
        'phones' => $online === 0 ? 'No phone is online and taking messages: queued messages wait.' : null,
        'queue' => $oldest !== null && $now - (int) $oldest > $queueLate
            ? 'The oldest queued message has waited ' . intdiv($now - (int) $oldest, 60) . ' min.' : null,
        'key' => key_problem(),
    ];
}

/**
 * Calls the due status callbacks. Retries 10 times, from 30 s up to about 4 hours apart.
 * $deadline (microtime): stop there, so a slow callback address cannot hold a web request for long.
 */
function run_callbacks(int $limit = 50, ?float $deadline = null): int
{
    $done = 0;
    $now = time();
    foreach (q('SELECT * FROM callbacks WHERE done = 0 AND next_at <= ? ORDER BY id LIMIT ' . $limit,
        [$now])->fetchAll() as $cb) {
        if ($deadline !== null && $deadline - microtime(true) < 0.5) {
            break;
        }
        $error = http_call($cb['method'], $cb['url'], $cb['body'], [], $ignored, $deadline);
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

/**
 * Whether the server may call this address: http(s) only, and — unless allow_private_callbacks — a host
 * that resolves only to public addresses (so a client cannot make the server reach its internal network).
 * Returns [null, curl --resolve entry or null] when allowed, or [reason, null].
 */
function url_check(string $url, ?bool $allowPrivate = null): array
{
    $parts = parse_url($url);
    if (!$parts || !preg_match('/^https?$/i', $parts['scheme'] ?? '') || ($parts['host'] ?? '') === '') {
        return ['invalid URL', null];
    }
    if ($allowPrivate ?? config()['allow_private_callbacks']) {
        return [null, null];
    }
    $host = trim($parts['host'], '[]');
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
        array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'), array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));
    if (!$ips) {
        $ips = @gethostbynamel($host) ?: [];
    }
    if (!$ips) {
        return ['host not found', null];
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return ['private or reserved address not allowed', null];
        }
    }
    // The checked address is the one used, so a second DNS answer cannot point elsewhere.
    $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
    return [null, $host . ':' . $port . ':' . (str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0])];
}

/**
 * Returns null on a 2xx answer, else the error. [$answer] gets the response body: only the first 64 KB are
 * read, the transfer stops there. The call ends by callback_timeout, or earlier at $deadline (microtime).
 */
function http_call(string $method, string $url, ?string $body, array $headers = [], ?string &$answer = null,
                   ?float $deadline = null): ?string
{
    [$refused, $resolve] = url_check($url);
    if ($refused !== null) {
        return $refused;
    }
    $ch = curl_init($url);
    $ms = (int) (config()['callback_timeout'] * 1000);
    if ($deadline !== null) {
        $ms = max(500, min($ms, (int) (($deadline - microtime(true)) * 1000)));
    }
    $answer = '';
    curl_setopt_array($ch, [
        CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$answer): int {
            $answer .= $chunk;
            // Returning less than was given stops the transfer (the status code is already known).
            return strlen($answer) > 65536 ? 0 : strlen($chunk);
        },
        CURLOPT_TIMEOUT_MS => $ms,
        CURLOPT_CONNECTTIMEOUT_MS => $ms,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'lmg-smsbridge/' . VERSION,
    ]);
    if ($resolve !== null) {
        curl_setopt($ch, CURLOPT_RESOLVE, [$resolve]);
    }
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
        $headers[] = 'Content-Type: application/json';
    }
    if ($headers) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    curl_exec($ch);
    $answer = substr($answer, 0, 65536);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($code >= 200 && $code < 300) {
        return null;
    }
    // A body cut at 64 KB is a curl write error: the status code is what counts.
    return $code > 0 ? "HTTP $code" : ($err !== '' ? $err : 'no answer');
}

/** Erases old data (run by cron). */
function purge(): void
{
    $cfg = config();
    $now = time();
    // Text: each client's own number of days (the admin's messages: the server's default).
    $ids = array_merge([0], array_map('intval', array_column(q('SELECT id FROM clients')->fetchAll(), 'id')));
    foreach ($ids as $id) {
        $days = text_days($id);
        if (!$cfg['keep_text'] && $days >= 0) {
            q("UPDATE messages SET text = NULL WHERE text IS NOT NULL AND client_id = ? AND created_at < ?
               AND status IN ('sent', 'delivered', 'undelivered', 'failed', 'expired')", [$id, $now - $days * 86400]);
        }
        // Rows last at least as long as their text (for ever when the client keeps it for ever).
        if (($cutoff = row_cutoff($id, $now)) !== null) {
            q('DELETE FROM callbacks WHERE message_id IN (SELECT id FROM messages WHERE client_id = ? AND created_at < ?)', [$id, $cutoff]);
            q('DELETE FROM messages WHERE client_id = ? AND created_at < ?', [$id, $cutoff]);
        }
    }
    // Messages of deleted clients.
    $cutoff = $now - (int) $cfg['retention_days'] * 86400;
    $known = implode(',', $ids);
    q("DELETE FROM callbacks WHERE message_id IN (SELECT id FROM messages WHERE client_id NOT IN ($known) AND created_at < ?)", [$cutoff]);
    q("DELETE FROM messages WHERE client_id NOT IN ($known) AND created_at < ?", [$cutoff]);
    q('DELETE FROM pairing_codes WHERE expires_at < ?', [time()]);
    q('DELETE FROM idempotency WHERE created_at < ?', [time() - 86400]);
    q('DELETE FROM auth_failures WHERE at < ?', [time() - 86400]);
}
