<?php
// lg-smsbridge — HTTP interfaces: Kannel sendsms, JSON API and the phone's API.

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
        return $c;
    }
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
    if (trim($text) === '') {
        return [[], 'Missing text'];
    }
    if (mb_strlen($text) > config()['max_text_length']) {
        return [[], 'Text too long'];
    }
    $numbers = [];
    foreach ($receivers as $r) {
        $n = normalize_number((string) $r);
        if ($n === null) {
            return [[], 'Invalid receiver number'];
        }
        $numbers[] = $n;
    }
    return [array_values(array_unique($numbers)), null];
}

// --- Kannel ------------------------------------------------------------------------------

function kannel_sendsms(): void
{
    $p = $_POST + $_GET;
    $client = check_client((string) ($p['username'] ?? $p['user'] ?? ''), (string) ($p['password'] ?? $p['pass'] ?? ''));
    if ($client === null) {
        text_response(403, 'Authorization failed for sendsms');
        return;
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
        header('WWW-Authenticate: Basic realm="lg-smsbridge"');
        json_response(401, ['error' => 'authentication required']);
        return;
    }
    $b = json_body();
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
    $out = [];
    foreach ($numbers as $n) {
        $id = enqueue((int) $client['id'], $n, (string) $b['text'], (string) ($b['from'] ?? ''), 'json', $callback, 0);
        $out[] = ['id' => $id, 'to' => $n, 'status' => 'queued'];
    }
    json_response(202, ['messages' => $out]);
}

function api_status(string $uid): void
{
    $client = basic_client();
    if ($client === null) {
        header('WWW-Authenticate: Basic realm="lg-smsbridge"');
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

function device_auth(): ?array
{
    if (!preg_match('/^Bearer\s+(\S+)$/i', authorization(), $m)) {
        return null;
    }
    return row('SELECT * FROM devices WHERE token_hash = ? AND active = 1', [token_hash($m[1])]);
}

function device_pair(): void
{
    $b = json_body();
    $code = normalize_code((string) ($b['code'] ?? ''));
    $name = trim((string) ($b['name'] ?? '')) ?: 'Android';
    $hash = token_hash($code);
    $ok = $code !== '' && q('DELETE FROM pairing_codes WHERE code_hash = ? AND expires_at >= ?',
        [$hash, time()])->rowCount() === 1;
    if (!$ok) {
        usleep(500000);
        json_response(403, ['error' => 'invalid or expired pairing code']);
        return;
    }
    $token = bin2hex(random_bytes(32));
    q('INSERT INTO devices (name, token_hash, app_version, created_at, last_seen_at) VALUES (?, ?, ?, ?, ?)',
        [mb_substr($name, 0, 100), token_hash($token), mb_substr((string) ($b['app_version'] ?? ''), 0, 32), time(), time()]);
    json_response(200, ['device_id' => (int) db()->lastInsertId(), 'token' => $token]);
}

function device_next(): void
{
    $d = device_auth();
    if ($d === null) {
        json_response(401, ['error' => 'invalid device token']);
        return;
    }
    $b = json_body();
    q('UPDATE devices SET last_seen_at = ?, app_version = ?, info = ? WHERE id = ?', [time(),
        mb_substr((string) ($b['app_version'] ?? $d['app_version']), 0, 32),
        mb_substr((string) ($b['info'] ?? ''), 0, 255), $d['id']]);
    [$message, $retry] = lease_next($d);
    json_response(200, ['message' => $message, 'retry_after' => $retry]);
}

function device_status(string $uid): void
{
    $d = device_auth();
    if ($d === null) {
        json_response(401, ['error' => 'invalid device token']);
        return;
    }
    $b = json_body();
    $status = (string) ($b['status'] ?? '');
    if (!in_array($status, ['sent', 'failed', 'delivered', 'undelivered'], true)) {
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
