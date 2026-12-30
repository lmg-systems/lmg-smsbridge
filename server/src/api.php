<?php
// lmg-smsbridge — HTTP interfaces: Kannel sendsms, JSON API and the phone's API.

declare(strict_types=1);

namespace SmsBridge;

function text_response(int $code, string $body, array $headers = []): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    foreach ($headers as $h) {
        header($h);
    }
    echo $body, "\n";
}

function json_response(int $code, array $data): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}

function json_body(): array
{
    $data = json_decode((string) file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

/** Authorization header; Apache with PHP-FPM may hide it (see .htaccess). */
function authorization(): string
{
    return $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
}

function check_client(string $user, string $pass): ?array
{
    $c = row('SELECT * FROM clients WHERE username = ? AND active = 1', [$user]);
    if ($c !== null && password_verify($pass, $c['password_hash'])) {
        clear_failures('client');
        return $c;
    }
    record_failure('client');
    usleep(300000);
    return null;
}

function basic_client(): ?array
{
    $user = $_SERVER['PHP_AUTH_USER'] ?? null;
    $pass = $_SERVER['PHP_AUTH_PW'] ?? null;
    if ($user === null && preg_match('/^Basic\s+(.+)$/i', authorization(), $m)) {
        [$user, $pass] = array_pad(explode(':', (string) base64_decode($m[1]), 2), 2, '');
    }
    return $user === null ? null : check_client($user, (string) $pass);
}

/** Validates receivers and text. Returns [numbers, error]. */
function validate_send(array $receivers, string $text): array
{
    if (!$receivers) {
        return [[], 'Missing receiver number'];
    }
    if (count($receivers) > ($max = (int) config()['max_recipients'])) {
        return [[], "Too many receivers: at most $max per request"];
    }
    if (trim($text) === '') {
        return [[], 'Missing text'];
    }
    if (mb_strlen($text) > config()['max_text_length']) {
        return [[], 'Text too long'];
    }
    $numbers = [];
    foreach ($receivers as $r) {
        [$n, $error] = check_number((string) $r);
        if ($n === null) {
            return [[], $error];
        }
        $numbers[] = $n;
    }
    return [array_values(array_unique($numbers)), null];
}

/** The refusal for numbers on the client's opt-out list (nothing of the request is queued). */
function opt_out_error(array $numbers): string
{
    return 'Recipient opted out: ' . implode(', ', $numbers) . ' sent STOP to this client; nothing was queued';
}

// --- Kannel ------------------------------------------------------------------------------

function kannel_sendsms(): void
{
    $p = $_POST + $_GET;
    $user = $p['username'] ?? $p['user'] ?? null;
    // The credentials: username/password parameters (Kannel), or HTTP Basic, which keeps them out of the URL.
    $basic = $user === null && (authorization() !== '' || isset($_SERVER['PHP_AUTH_USER']));
    $client = $basic ? basic_client() : check_client((string) $user, (string) ($p['password'] ?? $p['pass'] ?? ''));
    if ($client === null) {
        text_response(403, 'Authorization failed for sendsms');
        return;
    }
    if (isset($_GET['password']) || isset($_GET['pass'])) {
        // The password went in the URL, where web server and proxy logs may keep it: shown on the client's page.
        q('UPDATE clients SET kannel_get_at = ? WHERE id = ?', [time(), $client['id']]);
    }
    $text = (string) ($p['text'] ?? '');
    if (($p['charset'] ?? '') !== '' && strcasecmp((string) $p['charset'], 'UTF-8') !== 0) {
        $text = mb_convert_encoding($text, 'UTF-8', (string) $p['charset']);
    }
    $to = preg_split('/\s+/', trim((string) ($p['to'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    [$numbers, $error] = validate_send($to, $text);
    if ($error !== null) {
        text_response(400, $error);
        return;
    }
    $dlrUrl = (string) ($p['dlr-url'] ?? $p['dlr_url'] ?? '');
    $mask = (int) ($p['dlr-mask'] ?? $p['dlr_mask'] ?? 0);
    if ($dlrUrl !== '' && $mask === 0) {
        $mask = 1 | 2 | 16;
    }
    if ($stopped = opted_out_numbers((int) $client['id'], $numbers)) {
        text_response(400, opt_out_error($stopped));
        return;
    }
    if (($full = queue_full_error((int) $client['id'], count($numbers))) !== null) {
        text_response(429, $full, ['Retry-After: 60']);
        return;
    }
    $ids = [];
    foreach ($numbers as $n) {
        $ids[] = enqueue((int) $client['id'], $n, $text, (string) ($p['from'] ?? ''), 'kannel', $dlrUrl, $mask);
    }
    text_response(202, '0: Accepted for delivery', ['X-Message-Id: ' . implode(',', $ids)]);
}

// --- JSON API --------------------------------------------------------------------------

function api_send(): void
{
    $client = basic_client();
    if ($client === null) {
        header('WWW-Authenticate: Basic realm="lmg-smsbridge"');
        json_response(401, ['error' => 'authentication required']);
        return;
    }
    $b = json_body();
    // Idempotency-Key: a request sent again with the same key (after a timeout, say) gets the first answer
    // back and queues nothing more. Kept 24 hours.
    $key = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    $hash = hash('sha256', json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if ($key !== '') {
        if (!preg_match('/^[\x21-\x7e]{1,64}$/', $key)) {
            json_response(400, ['error' => 'Invalid Idempotency-Key: 1 to 64 visible ASCII characters']);
            return;
        }
        $seen = row('SELECT * FROM idempotency WHERE client_id = ? AND idem_key = ? AND created_at > ?',
            [$client['id'], $key, time() - 86400]);
        if ($seen !== null) {
            idempotent_replay($seen, $hash);
            return;
        }
    }
    $to = $b['to'] ?? [];
    $to = is_array($to) ? $to : [$to];
    [$numbers, $error] = validate_send($to, (string) ($b['text'] ?? ''));
    if ($error !== null) {
        json_response(400, ['error' => $error]);
        return;
    }
    $callback = (string) ($b['callback_url'] ?? '');
    if ($callback !== '' && !preg_match('#^https?://#i', $callback)) {
        json_response(400, ['error' => 'Invalid callback_url']);
        return;
    }
    if ($stopped = opted_out_numbers((int) $client['id'], $numbers)) {
        json_response(400, ['error' => opt_out_error($stopped), 'opted_out' => $stopped]);
        return;
    }
    if (($full = queue_full_error((int) $client['id'], count($numbers))) !== null) {
        header('Retry-After: 60');
        json_response(429, ['error' => $full, 'retry_after' => 60]);
        return;
    }
    $out = [];
    db()->beginTransaction();
    try {
        if ($key !== '') {
            // An expired row with this key goes; a request with the same key arriving at the same moment
            // waits here for this one (or fails on the key) and then gets its answer.
            q('DELETE FROM idempotency WHERE client_id = ? AND idem_key = ? AND created_at <= ?', [$client['id'], $key, time() - 86400]);
            q('INSERT INTO idempotency (client_id, idem_key, request_hash, response, created_at) VALUES (?, ?, ?, NULL, ?)',
                [$client['id'], $key, $hash, time()]);
        }
        foreach ($numbers as $n) {
            $id = enqueue((int) $client['id'], $n, (string) $b['text'], (string) ($b['from'] ?? ''), 'json', $callback, 0);
            $out[] = ['id' => $id, 'to' => $n, 'status' => 'queued'];
        }
        if ($key !== '') {
            q('UPDATE idempotency SET response = ? WHERE client_id = ? AND idem_key = ?',
                [json_encode(['messages' => $out], JSON_UNESCAPED_SLASHES), $client['id'], $key]);
        }
        db()->commit();
    } catch (\PDOException $e) {
        db()->rollBack();
        $seen = $key !== '' ? row('SELECT * FROM idempotency WHERE client_id = ? AND idem_key = ?', [$client['id'], $key]) : null;
        if ($seen === null) {
            throw $e;
        }
        idempotent_replay($seen, $hash);
        return;
    }
    json_response(202, ['messages' => $out]);
}

/** Answers a request whose Idempotency-Key was already used: the first answer, or 409 if the request differs. */
function idempotent_replay(array $seen, string $hash): void
{
    if (!hash_equals($seen['request_hash'], $hash)) {
        json_response(409, ['error' => 'Idempotency-Key already used for a different request']);
    } elseif ($seen['response'] === null) {
        json_response(409, ['error' => 'A request with this Idempotency-Key is still being processed']);
    } else {
        header('Idempotent-Replayed: true');
        json_response(202, json_decode($seen['response'], true));
    }
}

function api_status(string $uid): void
{
    $client = basic_client();
    if ($client === null) {
        header('WWW-Authenticate: Basic realm="lmg-smsbridge"');
        json_response(401, ['error' => 'authentication required']);
        return;
    }
    $m = row('SELECT * FROM messages WHERE uid = ? AND client_id = ?', [$uid, $client['id']]);
    if ($m === null) {
        json_response(404, ['error' => 'not found']);
        return;
    }
    json_response(200, [
        'id' => $m['uid'], 'to' => $m['to_number'], 'status' => $m['status'], 'error' => $m['error'],
        'created_at' => iso((int) $m['created_at']),
        'sent_at' => iso($m['sent_at'] === null ? null : (int) $m['sent_at']),
        'delivered_at' => iso($m['delivered_at'] === null ? null : (int) $m['delivered_at']),
    ]);
}

// --- Phone -----------------------------------------------------------------------------

/**
 * The phone that sent the request, or null after answering 401 (unknown token, counted as a
 * failed sign-in) or 403 (suspended: the phone keeps its pairing and asks again later).
 */
function device_auth(): ?array
{
    $d = preg_match('/^Bearer\s+(\S+)$/i', authorization(), $m)
        ? row('SELECT * FROM devices WHERE token_hash = ?', [token_hash($m[1])]) : null;
    if ($d === null) {
        record_failure('device');
        json_response(401, ['error' => 'invalid device token']);
        return null;
    }
    if (!$d['active']) {
        q('UPDATE devices SET last_seen_at = ? WHERE id = ?', [time(), $d['id']]);
        header('Retry-After: 60');
        json_response(403, ['error' => 'phone suspended', 'retry_after' => 60]);
        return null;
    }
    return $d;
}

/** Name shown for a phone: the administrator's alias, else the name the phone reports. */
function device_label(array $d): string
{
    return $d['alias'] !== '' ? $d['alias'] : $d['name'];
}

function device_pair(): void
{
    $b = json_body();
    $code = normalize_code((string) ($b['code'] ?? ''));
    $name = mb_substr(trim((string) ($b['name'] ?? '')) ?: 'Android', 0, 100);
    $key = preg_replace('/[^A-Za-z0-9._:-]/', '', mb_substr((string) ($b['device_key'] ?? ''), 0, 64));
    $version = mb_substr((string) ($b['app_version'] ?? ''), 0, 32);
    $ok = $code !== '' && q('DELETE FROM pairing_codes WHERE code_hash = ? AND expires_at >= ?',
        [token_hash($code), time()])->rowCount() === 1;
    if (!$ok) {
        record_failure('pair');
        usleep(500000);
        json_response(403, ['error' => 'invalid or expired pairing code']);
        return;
    }
    clear_failures('pair');
    $token = bin2hex(random_bytes(32));
    $now = time();
    // The same phone paired again (same device key) keeps its record: alias, limits and history.
    $existing = $key !== '' ? row('SELECT * FROM devices WHERE device_key = ?', [$key]) : null;
    if ($existing !== null) {
        q('UPDATE devices SET token_hash = ?, name = ?, app_version = ?, active = 1, last_seen_at = ? WHERE id = ?',
            [token_hash($token), $name, $version, $now, $existing['id']]);
        $id = (int) $existing['id'];
    } else {
        $cfg = config();
        q('INSERT INTO devices (name, token_hash, device_key, app_version, created_at, last_seen_at, limit_day, min_interval)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$name, token_hash($token), $key, $version, $now, $now, (int) $cfg['daily_cap'], (int) $cfg['min_interval_seconds']]);
        $id = (int) db()->lastInsertId();
    }
    $d = row('SELECT * FROM devices WHERE id = ?', [$id]);
    update_device_slug($d);
    json_response(200, ['device_id' => $id, 'token' => $token, 'name' => $d['name'], 'alias' => $d['alias']]);
}

/** The phone reports its name and app version (at start and when the name changes). */
function device_hello(): void
{
    $d = device_auth();
    if ($d === null) {
        return;
    }
    $b = json_body();
    $name = mb_substr(trim((string) ($b['name'] ?? '')), 0, 100) ?: $d['name'];
    // "paused": the app says whether the user paused it (it then keeps in touch with hello only).
    $paused = array_key_exists('paused', $b) ? (!empty($b['paused']) ? 1 : 0) : (int) $d['paused'];
    q('UPDATE devices SET name = ?, app_version = ?, last_seen_at = ?, paused = ? WHERE id = ?',
        [$name, mb_substr((string) ($b['app_version'] ?? $d['app_version']), 0, 32), time(), $paused, $d['id']]);
    // Phones paired before device keys existed get theirs now.
    $key = preg_replace('/[^A-Za-z0-9._:-]/', '', mb_substr((string) ($b['device_key'] ?? ''), 0, 64));
    if ($d['device_key'] === '' && $key !== '' && !val('SELECT COUNT(*) FROM devices WHERE device_key = ?', [$key])) {
        q('UPDATE devices SET device_key = ? WHERE id = ?', [$key, $d['id']]);
    }
    update_device_slug(row('SELECT * FROM devices WHERE id = ?', [$d['id']]));
    json_response(200, ['device_id' => (int) $d['id'], 'name' => $name, 'alias' => $d['alias'], 'server_version' => VERSION,
        'clients' => served_clients(row('SELECT * FROM devices WHERE id = ?', [$d['id']])), 'inbound' => (bool) $d['inbound']]);
}

/** The active clients whose messages this phone may send (both sides allow it), for the app's settings. */
function served_clients(array $device): array
{
    $out = [];
    foreach (q('SELECT * FROM clients WHERE active = 1 ORDER BY LOWER(name), id')->fetchAll() as $c) {
        if (may_send($c, $device)) {
            $out[] = ['name' => $c['name'], 'username' => $c['username']];
        }
    }
    return $out;
}

function device_next(): void
{
    $d = device_auth();
    if ($d === null) {
        return;
    }
    $b = json_body();
    // The mobile network, when the app sends it: {"operator": "…", "type": "LTE", "signal": 0–4}, and from the
    // ESP32 board also "dbm" (mobile RSSI), "wifi_dbm" (Wi-Fi RSSI) and "wifi_ip" (its address on that network).
    $net = is_array($b['network'] ?? null) ? $b['network'] : [];
    $signal = isset($net['signal']) && is_numeric($net['signal']) ? max(0, min(4, (int) $net['signal'])) : null;
    $ip = filter_var((string) ($net['wifi_ip'] ?? ''), FILTER_VALIDATE_IP) ?: '';
    $dbm = fn($k) => isset($net[$k]) && is_numeric($net[$k]) && (int) $net[$k] < 0 ? max(-150, (int) $net[$k]) : null;
    // Asking for messages means the phone is not paused.
    q('UPDATE devices SET last_seen_at = ?, app_version = ?, info = ?, operator = ?, net_type = ?, signal_level = ?, rssi_dbm = ?,
        wifi_dbm = ?, wifi_ip = ?, paused = 0 WHERE id = ?', [time(),
        mb_substr((string) ($b['app_version'] ?? $d['app_version']), 0, 32),
        mb_substr((string) ($b['info'] ?? ''), 0, 255),
        mb_substr(trim((string) ($net['operator'] ?? '')), 0, 64),
        mb_substr(preg_replace('/[^A-Za-z0-9+ .-]/', '', (string) ($net['type'] ?? '')), 0, 16),
        $signal, $dbm('dbm'), $dbm('wifi_dbm'), $ip, $d['id']]);
    [$message, $retry] = lease_next($d);
    if ($message !== null) {
        // Which client it is for, shown in the app's activity ("admin" = sent from the admin page).
        $message['client'] = (string) (val('SELECT c.username FROM messages m LEFT JOIN clients c ON c.id = m.client_id WHERE m.uid = ?',
            [$message['id']]) ?? 'admin');
    }
    // The phone's own limits and what it used, for the app's "12 / 200 today" (0 = no limit).
    $d = row('SELECT * FROM devices WHERE id = ?', [$d['id']]);
    $used = usage('device_id', (int) $d['id']);
    $phone = ['min_interval' => (int) $d['min_interval'], 'window' => $d['window_start'] !== '' && $d['window_end'] !== ''
        ? $d['window_start'] . '–' . $d['window_end'] : ''];
    foreach (['hour' => 'limit_hour', 'day' => 'limit_day', 'week' => 'limit_week', 'month' => 'limit_month'] as $k => $f) {
        $phone["limit_$k"] = (int) $d[$f];
        $phone["used_$k"] = $used[$f];
    }
    json_response(200, ['message' => $message, 'retry_after' => $retry, 'phone' => $phone, 'server_version' => VERSION,
        'clients' => served_clients($d), 'inbound' => (bool) $d['inbound']]);
}

function device_status(string $uid): void
{
    $d = device_auth();
    if ($d === null) {
        return;
    }
    $b = json_body();
    $status = (string) ($b['status'] ?? '');
    if (!in_array($status, ['sent', 'failed', 'delivered', 'undelivered', 'uncertain'], true)) {
        json_response(400, ['error' => 'invalid status']);
        return;
    }
    q('UPDATE devices SET last_seen_at = ? WHERE id = ?', [time(), $d['id']]);
    $error = device_report($d, $uid, $status, (string) ($b['error'] ?? ''));
    if ($error === 'unknown message') {
        json_response(404, ['error' => $error]);
    } elseif ($error !== null) {
        json_response(409, ['error' => $error]);
    } else {
        json_response(200, ['ok' => true]);
    }
}
