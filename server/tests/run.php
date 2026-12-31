<?php
// lmg-smsbridge — end-to-end test with SQLite and PHP's built-in server.
// Usage: php tests/run.php

declare(strict_types=1);

namespace SmsBridge;

$dir = sys_get_temp_dir() . '/smsbridge-test-' . getmypid();
mkdir($dir);
$cfgFile = "$dir/config.php";
file_put_contents($cfgFile, '<?php return ' . var_export([
    'db' => ['dsn' => "sqlite:$dir/db.sqlite"],
    'min_interval_seconds' => 0,
    'daily_cap' => 3,
    'lease_seconds' => 2,
    'max_attempts' => 2,
    // The callback sink runs on 127.0.0.1.
    'allow_private_callbacks' => true,
    'text_key_file' => "$dir/text.key",
    'setup_code_file' => "$dir/setup.code",
    // The test server is plain HTTP on 127.0.0.1 (the refusal is tested by switching this on).
    'require_https' => false,
    'uncertain_seconds' => 2,
], true) . ';');
putenv("SMSBRIDGE_CONFIG=$cfgFile");

require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/queue.php';
require dirname(__DIR__) . '/src/inbound.php';
require dirname(__DIR__) . '/src/admin.php';  // its helpers are checked directly too
ensure_schema();

$port = 18000 + getmypid() % 1000;
$sink = "$dir/sink.log";
$public = dirname(__DIR__) . '/public';
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $public, "$public/index.php"],
    [1 => ['file', "$dir/server.log", 'a'], 2 => ['file', "$dir/server.log", 'a']], $pipes);
// Callback sink: records every request it gets.
file_put_contents("$dir/sink.php", '<?php file_put_contents(' . var_export($sink, true)
    . ', $_SERVER["REQUEST_METHOD"] . " " . $_SERVER["REQUEST_URI"] . " " . file_get_contents("php://input")
    . " sig=" . ($_SERVER["HTTP_X_SMSBRIDGE_SIGNATURE"] ?? "") . " ts=" . ($_SERVER["HTTP_X_SMSBRIDGE_TIMESTAMP"] ?? "") . "\n", FILE_APPEND);
    if (str_starts_with($_SERVER["REQUEST_URI"], "/fail")) { http_response_code(500); }
    if (str_starts_with($_SERVER["REQUEST_URI"], "/slow")) { sleep(3); }
    if (str_starts_with($_SERVER["REQUEST_URI"], "/big")) { echo str_repeat("x", 300000); }');
$sinkPort = $port + 1000;
$sinkSrv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$sinkPort", "$dir/sink.php"],
    [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes2);
usleep(600000);

$base = "http://127.0.0.1:$port";
$fails = 0;
function check(bool $ok, string $what): void
{
    global $fails;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) {
        $fails++;
    }
}
function http(string $method, string $url, ?array $json = null, array $headers = [], ?array $form = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HEADER => true]);
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    } elseif ($form !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = (string) curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hsize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $body = substr($raw, $hsize);
    return [$code, $body, json_decode($body, true), substr($raw, 0, $hsize)];
}

try {
    // Client and pairing code, as the admin page would create them.
    q('INSERT INTO clients (name, username, password_hash, created_at) VALUES (?, ?, ?, ?)',
        ['MyApp', 'myapp', password_hash('secret-1', PASSWORD_DEFAULT), time()]);
    $code = new_pairing_code();

    echo "Kannel interface\n";
    [$c, $b] = http('GET', "$base/cgi-bin/sendsms?username=myapp&password=wrong&to=%2B351912345678&text=x");
    check($c === 403 && trim($b) === 'Authorization failed for sendsms', 'wrong password → 403');
    [$c, $b] = http('GET', "$base/cgi-bin/sendsms?username=myapp&password=secret-1&to=12&text=x");
    check($c === 400 && str_starts_with(trim($b), 'Invalid receiver number'), 'invalid number → 400');
    [$c, $b] = http('GET', "$base/cgi-bin/sendsms?username=myapp&password=secret-1&to=912345678&text=x");
    check($c === 400 && str_contains($b, 'India (+91) have 10 digits') && str_contains($b, 'this one has 7'),
        'national number without country code → 400 with the reason');
    check(check_number('+351 912 345 678')[0] === '+351912345678' && check_number('+35191234567')[0] === null
        && check_number('00447911123456')[0] === '+447911123456' && check_number('+3725123456')[0] === '+3725123456',
        'lengths are checked per country code');
    check(error_hint('RESULT_RIL_MODEM_ERR (111)') !== null && str_contains(error_hint('RESULT_RIL_MODEM_ERR (111)'), 'number')
        && error_hint('RESULT_ERROR_NO_SERVICE (4)') !== null && error_hint('') === null && error_hint('weird') === null,
        'phone errors get a plain-language hint');
    $dlr = rawurlencode("http://127.0.0.1:$sinkPort/dlr?type=%d&to=%p&id=%I");
    [$c, $b, , $h] = http('GET', "$base/cgi-bin/sendsms?username=myapp&password=secret-1&to=00351912345678"
        . "&text=" . rawurlencode('Código: 123456') . "&from=MyApp&dlr-mask=27&dlr-url=$dlr");
    check($c === 202 && trim($b) === '0: Accepted for delivery', 'accepted → 202 "0: Accepted for delivery"');
    preg_match('/X-Message-Id: ([0-9a-f]{32})/i', $h, $mm);
    $kid = $mm[1] ?? '';
    check($kid !== '', 'X-Message-Id header');
    check(val("SELECT kannel_get_at FROM clients WHERE username = 'myapp'") !== null, 'a password in the URL is noted on the client');
    q("UPDATE clients SET kannel_get_at = NULL WHERE username = 'myapp'");
    [$c] = http('POST', "$base/cgi-bin/sendsms", null, [], ['username' => 'myapp', 'password' => 'secret-1', 'to' => '+351912345670', 'text' => 'p']);
    [$c2] = http('POST', "$base/cgi-bin/sendsms", null, ['Authorization: Basic ' . base64_encode('myapp:secret-1')],
        ['to' => '+351912345670', 'text' => 'b']);
    [$c3] = http('POST', "$base/cgi-bin/sendsms", null, ['Authorization: Basic ' . base64_encode('myapp:wrong')],
        ['to' => '+351912345670', 'text' => 'b']);
    check($c === 202 && $c2 === 202 && $c3 === 403 && val("SELECT kannel_get_at FROM clients WHERE username = 'myapp'") === null,
        'Kannel by POST, or with HTTP Basic: accepted, nothing noted');
    q("UPDATE clients SET kannel_get_at = ? WHERE username = 'myapp'", [time()]);
    q("DELETE FROM messages WHERE to_number = '+351912345670'");

    echo "JSON interface\n";
    $auth = ['Authorization: Basic ' . base64_encode('myapp:secret-1')];
    [$c, , $j] = http('POST', "$base/api/v1/messages", ['to' => ['+351 913 000 000'], 'text' => 'Olá',
        'callback_url' => "http://127.0.0.1:$sinkPort/json"], $auth);
    check($c === 202 && $j['messages'][0]['to'] === '+351913000000', 'send → 202 with normalized number');
    $jid = $j['messages'][0]['id'];
    [$c] = http('POST', "$base/api/v1/messages", ['to' => '+351913000000', 'text' => 'x']);
    check($c === 401, 'no credentials → 401');

    echo "Phone\n";
    [$c] = http('POST', "$base/device/v1/pair", ['code' => 'AAAA-BBBB']);
    check($c === 403, 'wrong pairing code → 403');
    [$c, , $j] = http('POST', "$base/device/v1/pair", ['code' => strtolower($code), 'name' => 'Teste', 'app_version' => '0.1.0']);
    check($c === 200 && strlen($j['token'] ?? '') === 64, 'pair → token');
    $tok = ['Authorization: Bearer ' . $j['token']];
    [$c] = http('POST', "$base/device/v1/pair", ['code' => $code]);
    check($c === 403, 'pairing code works only once');
    [$c] = http('POST', "$base/device/v1/next", [], ['Authorization: Bearer nope']);
    check($c === 401, 'bad token → 401');

    [$c, , $j] = http('POST', "$base/device/v1/next", ['info' => 'battery 90%',
        'network' => ['operator' => 'Carrier', 'type' => 'LTE', 'signal' => 9, 'dbm' => -71, 'wifi_dbm' => -50,
            'wifi_ip' => '10.0.0.20']], $tok);
    check($c === 200 && $j['message']['id'] === $kid && $j['message']['text'] === 'Código: 123456'
        && $j['message']['to'] === '+351912345678' && $j['message']['client'] === 'myapp', 'next → first message (FIFO, UTF-8), with its client');
    $dv = row("SELECT * FROM devices WHERE name = 'Teste'");
    check($dv['operator'] === 'Carrier' && $dv['net_type'] === 'LTE' && (int) $dv['signal_level'] === 4,
        'next stores the mobile network (signal capped at 4)');
    check((int) $dv['rssi_dbm'] === -71 && (int) $dv['wifi_dbm'] === -50 && $dv['wifi_ip'] === '10.0.0.20', 'next stores the dBm values and the Wi-Fi address');
    $html = \SmsBridge\network_html($dv);
    check(str_contains($html, 'Mobile signal 4/4, -71 dBm') && str_contains($html, 'Carrier · LTE') && str_contains($html, 'Wi-Fi · 10.0.0.20')
        && \SmsBridge\app_label('1.1.2') === "android\n1.1.2" && \SmsBridge\app_label('esp32-0.3.0') === "esp32\n0.3.0"
        && \SmsBridge\when_2lines(mktime(20, 38, 0, 12, 7, 2025)) === "Dec 7\n20:38",
        'phones table: signal bars with dBm tooltip, app label, date and time on two lines');
    check(isset($j['phone']['limit_day'], $j['phone']['used_day'], $j['phone']['min_interval']) && $j['phone']['used_day'] === 1
        && $j['server_version'] === \SmsBridge\VERSION, 'next answers with the phone\'s limits and usage');
    check(($j['clients'][0]['username'] ?? '') === 'myapp', 'next lists the clients this phone serves');
    [$c, , $j] = http('POST', "$base/device/v1/hello", ['name' => 'Teste', 'paused' => true], $tok);
    check($c === 200 && (int) val("SELECT paused FROM devices WHERE name = 'Teste'") === 1 && isset($j['clients']),
        'hello with paused marks the phone paused, and lists its clients');
    [$c] = http('POST', "$base/device/v1/hello", ['name' => 'Teste'], $tok);
    check((int) val("SELECT paused FROM devices WHERE name = 'Teste'") === 1, '…a hello without the flag keeps it');
    // (asking for messages clears it: device_next sets paused = 0; not called here, it would take a queued message)
    q("UPDATE devices SET paused = 0 WHERE name = 'Teste'");
    [$c, , $j] = http('POST', "$base/device/v1/messages/$kid/status", ['status' => 'sent'], $tok);
    check($c === 200, 'report sent');
    [$c] = http('POST', "$base/device/v1/messages/$kid/status", ['status' => 'sent'], $tok);
    check($c === 200, 'repeated report is harmless');
    $stored = (string) val('SELECT text FROM messages WHERE uid = ?', [$kid]);
    check(str_starts_with($stored, 'enc1:') && !str_contains($stored, '123456') && unseal($stored) === 'Código: 123456',
        'text kept after sending, encrypted in the database');
    $e2 = seal('Olá — openssl', false);
    check(str_starts_with($e2, 'enc2:') && unseal($e2) === 'Olá — openssl' && unseal('enc2:' . base64_encode(str_repeat('x', 40))) === null,
        'without libsodium the text is sealed with AES-256-GCM, and read back');
    check(is_file("$dir/text.key") && (fileperms("$dir/text.key") & 0777) === 0600, 'the key is in its own file, readable only by the server'); 
    [$c] = http('POST', "$base/device/v1/messages/$kid/status", ['status' => 'delivered'], $tok);
    check($c === 200 && val('SELECT status FROM messages WHERE uid = ?', [$kid]) === 'delivered', 'report delivered');
    [$c] = http('POST', "$base/device/v1/messages/$kid/status", ['status' => 'failed'], $tok);
    check($c === 409, 'delivered → failed refused (409)');

    [$c, , $j] = http('POST', "$base/device/v1/next", [], $tok);
    check($j['message']['id'] === $jid, 'next → JSON message');
    // Not reported, and the phone asks again: it never got it (the answer was lost), so it is given again.
    sleep(3);
    [$c, , $j] = http('POST', "$base/device/v1/next", [], $tok);
    check(($j['message']['id'] ?? '') === $jid && (int) val('SELECT attempts FROM messages WHERE uid = ?', [$jid]) === 1,
        'a phone asking again never got its message: given again, the lost answer not counted as an attempt');
    http('POST', "$base/device/v1/messages/$jid/status", ['status' => 'failed', 'error' => 'RESULT_ERROR_NO_SERVICE'], $tok);
    [$c, , $j] = http('GET', "$base/api/v1/messages/$jid", null, $auth);
    check($j['status'] === 'failed' && $j['error'] === 'RESULT_ERROR_NO_SERVICE', 'JSON status shows failure and error');

    [$c, , $j] = http('POST', "$base/device/v1/next", [], $tok);
    check($j['message'] === null && $j['retry_after'] === 5, 'empty queue → retry_after 5');

    echo "Limits\n";
    for ($i = 0; $i < 3; $i++) {
        enqueue(1, '+351910000000', "n$i", '', '', '', 0);
    }
    for ($i = 0; $i < 2; $i++) { // with the first message, 3 sent
        [, , $j] = http('POST', "$base/device/v1/next", [], $tok);
        http('POST', "$base/device/v1/messages/{$j['message']['id']}/status", ['status' => 'sent'], $tok);
    }
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok);
    check($j['message'] === null && $j['retry_after'] >= 60, 'daily cap (3 sent in 24 h) → wait');

    echo "Second phone, names and client limits\n";
    $code2 = new_pairing_code();
    [$c, , $j] = http('POST', "$base/device/v1/pair", ['code' => $code2, 'name' => 'Phone 2', 'device_key' => 'key-2']);
    $d2 = (int) $j['device_id'];
    $tok2 = ['Authorization: Bearer ' . $j['token']];
    check($c === 200 && val('SELECT device_key FROM devices WHERE id = ?', [$d2]) === 'key-2', 'pair stores the device key');
    [$c, , $j] = http('POST', "$base/device/v1/hello", ['name' => 'Renamed', 'app_version' => '0.2.0'], $tok2);
    check($c === 200 && $j['name'] === 'Renamed' && val('SELECT name FROM devices WHERE id = ?', [$d2]) === 'Renamed',
        'hello updates the phone name');
    check(val('SELECT slug FROM devices WHERE id = ?', [$d2]) === 'renamed'
        && val('SELECT slug FROM devices WHERE id = 1') === 'teste', 'phones get slugs from their names');
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);            // drains the message left by the cap test
    http('POST', "$base/device/v1/messages/{$j['message']['id']}/status", ['status' => 'sent'], $tok2);

    $used = (int) val("SELECT COUNT(*) FROM messages WHERE client_id = 1 AND taken_at > ? AND status IN ('leased','sent','delivered','undelivered')", [time() - 3600]);
    q('UPDATE clients SET limit_hour = ? WHERE id = 1', [$used]);
    $held = enqueue(1, '+351910000009', 'held', '', '', '', 0);
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);
    check($j['message'] === null && val('SELECT status FROM messages WHERE uid = ?', [$held]) === 'queued',
        'client over its hourly limit: message stays queued');
    q('UPDATE clients SET limit_hour = 0, min_interval = 3600, last_taken_at = ? WHERE id = 1', [time()]);
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);
    check($j['message'] === null, 'client minimum gap: message waits');
    q('UPDATE clients SET min_interval = 0 WHERE id = 1');
    $start = date('H:i', time() + 7200);
    $end = date('H:i', time() + 10800);
    q('UPDATE devices SET window_start = ?, window_end = ? WHERE id = ?', [$start, $end, $d2]);
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);
    check($j['message'] === null && $j['retry_after'] === 60, 'phone outside its sending window: waits (asks again within 60 s)');
    q("UPDATE devices SET window_start = '', window_end = '' WHERE id = ?", [$d2]);
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);
    check(($j['message']['id'] ?? '') === $held, 'limits lifted: the held message goes out');
    http('POST', "$base/device/v1/messages/$held/status", ['status' => 'sent'], $tok2);

    // Limits count SMS parts.
    q('UPDATE devices SET limit_day = 0 WHERE id = ?', [$d2]);
    $used = usage('client_id', 1)['limit_hour'];
    q('UPDATE clients SET limit_hour = ? WHERE id = 1', [$used + 2]);
    $long = enqueue(1, '+351910000006', str_repeat('x', 400), '', '', '', 0);
    $short = enqueue(1, '+351910000006', 'short', '', '', '', 0);
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);
    check((int) val('SELECT parts FROM messages WHERE uid = ?', [$long]) === 3 && $j['message'] === null,
        'a 3-part message does not fit in 2 free SMS: it waits');
    check(val('SELECT status FROM messages WHERE uid = ?', [$short]) === 'queued',
        'a later 1-SMS message of the same client does not overtake it (sending order kept)');
    q('UPDATE clients SET limit_hour = ? WHERE id = 1', [$used + 3]);
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);
    check(($j['message']['id'] ?? '') === $long, 'with 3 free SMS it goes');
    http('POST', "$base/device/v1/messages/$long/status", ['status' => 'sent'], $tok2);
    check(usage('client_id', 1)['limit_hour'] === $used + 3, 'usage counts it as 3 SMS');
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);
    check($j['message'] === null, 'the short one now waits for its own room (the window is full)');
    q('UPDATE clients SET limit_hour = 0 WHERE id = 1');
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);
    check(($j['message']['id'] ?? '') === $short, '…and goes after the long one, in order');
    http('POST', "$base/device/v1/messages/$short/status", ['status' => 'sent'], $tok2);
    q('UPDATE clients SET limit_hour = 0 WHERE id = 1');
    q("INSERT INTO clients (name, username, password_hash, limit_hour, created_at) VALUES ('Big', 'big', 'x', 2, ?)", [time()]);
    $bigId = (int) db()->lastInsertId();
    $big = enqueue($bigId, '+351910000005', str_repeat('y', 400), '', '', '', 0);
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);
    check(($j['message']['id'] ?? '') === $big, 'a message bigger than the limit goes when the window is empty');
    http('POST', "$base/device/v1/messages/$big/status", ['status' => 'sent'], $tok2);
    $after = enqueue($bigId, '+351910000005', 'small', '', '', '', 0);
    [, , $j] = http('POST', "$base/device/v1/next", [], $tok2);
    check($j['message'] === null, '…and then the window is full');
    q('DELETE FROM messages WHERE uid = ?', [$after]);

    q('UPDATE clients SET ttl_seconds = 60 WHERE id = 1');
    $old = enqueue(1, '+351910000008', 'old', '', '', '', 0);
    q('UPDATE messages SET created_at = ? WHERE uid = ?', [time() - 120, $old]);
    q('UPDATE devices SET active = 0 WHERE id = ?', [$d2]);
    http('POST', "$base/device/v1/next", [], $tok);                        // runs the housekeeping
    check(val('SELECT status FROM messages WHERE uid = ?', [$old]) === 'expired', 'message older than the client lifetime expires');
    q('UPDATE devices SET active = 1 WHERE id = ?', [$d2]);

    q("UPDATE devices SET alias = 'Office phone', limit_hour = 7 WHERE id = ?", [$d2]);
    $code3 = new_pairing_code();
    [$c, , $j] = http('POST', "$base/device/v1/pair", ['code' => $code3, 'name' => 'Phone 2 again', 'device_key' => 'key-2']);
    $tok2b = ['Authorization: Bearer ' . ($j['token'] ?? '')];
    check($c === 200 && (int) $j['device_id'] === $d2 && $j['alias'] === 'Office phone'
        && (int) val('SELECT limit_hour FROM devices WHERE id = ?', [$d2]) === 7, 'pairing again with the same key keeps alias and limits');
    [$c] = http('POST', "$base/device/v1/next", [], $tok2);
    check($c === 401, 'pairing again replaces the old token');

    echo "Callbacks\n";
    usleep(500000);
    $log = is_file($sink) ? file_get_contents($sink) : '';
    check(str_contains($log, "GET /dlr?type=8&to=%2B351912345678&id=$kid"), 'Kannel DLR for sent (type 8)');
    check(str_contains($log, "GET /dlr?type=1&to=%2B351912345678&id=$kid"), 'Kannel DLR for delivered (type 1)');
    check(str_contains($log, 'POST /json {"id":"' . $jid . '","to":"+351913000000","status":"failed"'), 'JSON callback for failed');

    echo "Admin\n";
    // Signed-in session (cookie jar) for the admin pages.
    $jar = "$dir/cookies.txt";
    $admin = function (string $method, string $url, ?array $form = null) use ($jar): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_CUSTOMREQUEST => $method]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $body = (string) curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$code, $body];
    };
    $csrfOf = fn(string $html) => preg_match('/name="csrf" value="([0-9a-f]+)"/', $html, $mm) ? $mm[1] : '';
    $pwOf = fn(string $html) => preg_match('/<code id="newpw">([A-Za-z0-9]+)<\/code>/', $html, $mm) ? $mm[1] : '';

    [$c, $b] = $admin('GET', "$base/admin");
    $setupCode = trim((string) @file_get_contents("$dir/setup.code"));
    check($c === 200 && str_contains($b, 'installation code') && !str_contains($b, 'Generate the admin password')
        && preg_match('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$/', $setupCode) === 1 && !str_contains($b, $setupCode),
        'fresh install: /admin asks for the installation code the server wrote to a file (not shown on the page)');
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'setup_generate']);
    [$c, $b] = $admin('GET', "$base/admin");
    check(!str_contains($b, 'I have copied the password'), 'no password is generated before the code');
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'setup_unlock', 'code' => 'AAAA-BBBB-CCCC-DDDD']);
    [$c, $b] = $admin('GET', "$base/admin");
    check(str_contains($b, 'Wrong installation code') && (int) val("SELECT COUNT(*) FROM auth_failures WHERE scope = 'admin'") === 1,
        'a wrong installation code counts as a failed sign-in');
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'setup_unlock', 'code' => strtolower(str_replace('-', ' ', $setupCode))]);
    [$c, $b] = $admin('GET', "$base/admin");
    check(str_contains($b, 'Generate the admin password') && !str_contains($b, 'type="password"'),
        'the right code (any case, spaces instead of dashes) opens the password step');
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'setup_generate']);
    [$c, $b] = $admin('GET', "$base/admin");
    $adminPw = $pwOf($b);
    check(strlen($adminPw) === 24 && str_contains($b, 'I have copied the password') && admin_hash() === '',
        'the server generates a 24-character password, not in use before confirming');
    $setupCsrf = $csrfOf($b);
    [$c] = $admin('POST', "$base/admin", ['csrf' => $setupCsrf, 'action' => 'setup_confirm']);
    check($c === 302 && password_verify($adminPw, (string) setting('admin_password_hash')) && !is_file("$dir/setup.code"),
        'confirming stores it, signs in and deletes the installation code');
    [$c] = $admin('POST', "$base/admin", ['csrf' => $setupCsrf, 'action' => 'setup_confirm']);   // sent twice
    [$c2, $b] = $admin('GET', "$base/admin");
    check($c === 302 && str_contains($b, 'That page had expired') && password_verify($adminPw, admin_hash()),
        'the same confirmation sent twice returns to the dashboard, nothing changed');
    $failures = (int) val("SELECT COUNT(*) FROM auth_failures WHERE scope = 'admin'");
    [$c] = http('POST', "$base/admin", null, [], ['csrf' => 'old', 'action' => 'test']);
    check($c === 302 && (int) val("SELECT COUNT(*) FROM auth_failures WHERE scope = 'admin'") === $failures,
        'a stale form sent without a session is not a failed sign-in');
    [$c, $b] = http('GET', "$base/admin");
    check($c === 200 && str_contains($b, 'type="password"'), 'other browsers now get the sign-in form');
    [$c] = http('POST', "$base/admin", null, [], ['username' => 'admin', 'password' => 'wrong']);
    check($c === 200, 'wrong admin password stays on sign-in');
    [$c, $b] = $admin('GET', "$base/admin");
    check(str_contains($b, 'View history'), 'dashboard links to the history');
    check(str_contains($b, 'data-live="messages"') && str_contains($b, 'data-fold="clients"') && str_contains($b, 'id="testto"'),
        'dashboard has live parts, folding cards and the country-aware number field');
    [$c, $b] = $admin('GET', "$base/admin/live");
    $j = json_decode($b, true);
    check($c === 200 && is_array($j) && isset($j['stats'], $j['clients'], $j['phones'], $j['messages'])
        && str_contains($j['messages'], '<table>') && str_contains($j['phones_sum'], 'phone'), '/admin/live sends the changing parts as JSON');
    [$c, $b] = http('GET', "$base/admin/live");
    check(!str_contains($b, '"messages"') && str_contains($b, 'type="password"'), '/admin/live needs a signed-in admin');
    [$c, $b] = $admin('GET', "$base/admin/history");
    check($c === 200 && str_contains($b, '<h2>History</h2>') && str_contains($b, val('SELECT COUNT(*) FROM messages') . ' messages'), 'history lists all messages');
    [$c, $b] = $admin('GET', "$base/admin/history?status=failed");
    check(str_contains($b, '1 message ') && str_contains($b, 'RESULT_<wbr>ERROR_<wbr>NO_<wbr>SERVICE'), 'history filters by status');
    [$c, $b] = $admin('GET', "$base/admin/history?to=913");
    check(str_contains($b, '1 message ') && str_contains($b, '+351913000000'), 'history filters by number');
    [$c, $b] = $admin('GET', "$base/admin/clients/myapp");
    check(str_contains($b, 'sends its password in the URL'), 'the client page warns that its password goes in the URL');
    preg_match('/name="csrf" value="([0-9a-f]+)"/', $b, $mm);
    $form = ['csrf' => $mm[1] ?? '', 'action' => 'client_save', 'id' => 1, 'name' => 'MyApp', 'limit_hour' => 10,
        'limit_day' => 100, 'limit_week' => 0, 'limit_month' => 1000, 'min_interval' => 5, 'window_start' => '08:00',
        'window_end' => '22:00', 'ttl_minutes' => 90, 'back' => '/admin/clients/myapp'];
    [$c] = $admin('POST', "$base/admin", $form);
    $cl = row('SELECT * FROM clients WHERE id = 1');
    check($c === 302 && (int) $cl['limit_hour'] === 10 && (int) $cl['limit_month'] === 1000 && (int) $cl['ttl_seconds'] === 5400
        && $cl['window_start'] === '08:00', 'admin edits client limits');
    [$c, $b] = $admin('GET', "$base/admin/clients/myapp");
    check(str_contains($b, 'Client saved.') && str_contains($b, 'used now:'), 'client page shows the result and usage');
    [$c] = $admin('POST', "$base/admin", ['window_end' => ''] + $form);
    [$c, $b] = $admin('GET', "$base/admin/clients/myapp");
    check(str_contains($b, 'needs both times'), 'half a sending window is refused');
    [$c] = $admin('POST', "$base/admin", ['csrf' => $form['csrf'], 'action' => 'device_save', 'id' => $d2, 'alias' => 'Desk',
        'limit_hour' => 0, 'limit_day' => 50, 'limit_week' => 0, 'limit_month' => 0, 'min_interval' => 2,
        'window_start' => '', 'window_end' => '']);
    check(val('SELECT alias FROM devices WHERE id = ?', [$d2]) === 'Desk'
        && (int) val('SELECT limit_day FROM devices WHERE id = ?', [$d2]) === 50, 'admin edits phone alias and limits');
    [$c, $b] = $admin('GET', "$base/admin");
    check(str_contains($b, 'Desk') && str_contains($b, '10/h · 100/day · 1000/30 days · 5 s gap · 08:00–22:00 · expires 90 min'),
        'dashboard shows aliases and limits');
    check(str_contains($b, 'href="/admin/phones/desk"') && str_contains($b, 'href="/admin/clients/myapp"')
        && !preg_match('/[?&](amp;)?id=/', $b), 'dashboard links use slugs, not ids');
    q("INSERT INTO clients (name, username, password_hash, created_at) VALUES ('Acme', 'acme', 'x', ?)", [time()]);
    [$c, $b] = $admin('GET', "$base/admin");
    check(strpos($b, '<code>acme</code>') < strpos($b, '<code>myapp</code>')
        && strpos($b, '>Desk<') < strpos($b, '>Teste<'), 'clients sorted by name, phones by alias');
    [$c, $b] = $admin('GET', "$base/admin/phones/desk");
    check($c === 200 && str_contains($b, '<h2><span class="ttl">Phone: Desk</span>'), 'phone page found by its slug');
    [$c] = $admin('GET', "$base/admin/phones/office-phone");
    check($c === 404, 'old phone slug gives 404 after the alias changed');
    [$c, $b] = $admin('GET', "$base/admin/history?client=myapp");
    check(str_contains($b, val('SELECT COUNT(*) FROM messages WHERE client_id = 1') . ' messages')
        && !str_contains($b, '+351910000005'), 'history filters by client username');
    [$c] = $admin('GET', "$base/admin/clients/nobody");
    check($c === 404, 'unknown client gives 404');
    [$c, $b] = $admin('GET', "$base/admin/history?from=2000-01-01&until=2000-01-02");
    check(str_contains($b, '0 messages') && str_contains($b, 'No messages.'), 'history filters by dates');

    echo "Deleting a client and the integration guide\n";
    $acme = (int) val("SELECT id FROM clients WHERE username = 'acme'");
    $waiting = enqueue($acme, '+351910000007', 'waiting', '', '', '', 0);
    [$c, $b] = $admin('GET', "$base/admin/clients/acme");
    preg_match('/name="csrf" value="([0-9a-f]+)"/', $b, $mm);
    check(str_contains($b, 'Delete client'), 'client page offers Delete');
    $admin('POST', "$base/admin", ['csrf' => $mm[1] ?? '', 'action' => 'client_delete', 'id' => $acme]);
    check(val("SELECT COUNT(*) FROM clients WHERE username = 'acme'") == 0
        && val('SELECT status FROM messages WHERE uid = ?', [$waiting]) === 'failed', 'deleting a client cancels its queued messages');
    [$c, $b] = $admin('GET', "$base/admin/history");
    check(str_contains($b, 'deleted client'), 'history marks messages of deleted clients');
    [$c, $b] = http('GET', "$base/docs");
    check($c === 200 && str_contains($b, 'Integration guide') && str_contains($b, "http://127.0.0.1:$port/api/v1/messages")
        && str_contains($b, 'copyText'), 'integration guide is public, with this server\'s address in the examples');

    echo "Several phones: assignment, backup, balanced distribution\n";
    q('UPDATE devices SET active = 0');                                   // only the two phones below take part
    $pairPhone = function (string $key) use ($base): array {
        [, , $j] = http('POST', "$base/device/v1/pair", ['code' => new_pairing_code(), 'name' => $key, 'device_key' => $key]);
        return [(int) $j['device_id'], ['Authorization: Bearer ' . $j['token']]];
    };
    [$p5, $t5] = $pairPhone('phone-5');
    [$p6, $t6] = $pairPhone('phone-6');
    q("UPDATE devices SET limit_day = 0, min_interval = 0 WHERE id IN (?, ?)", [$p5, $p6]);
    q("INSERT INTO clients (name, username, password_hash, created_at) VALUES ('Dist', 'dist', 'x', ?)", [time()]);
    $dist = (int) db()->lastInsertId();
    $next = fn(array $tok) => http('POST', "$base/device/v1/next", [], $tok)[2];
    $sent = fn(string $uid, array $tok) => http('POST', "$base/device/v1/messages/$uid/status", ['status' => 'sent'], $tok);

    q('UPDATE devices SET clients_restricted = 1 WHERE id = ?', [$p5]);   // phone 5: only its clients (none yet)
    $m = enqueue($dist, '+351910000004', 'a', '', '', '', 0);
    check($next($t5)['message'] === null, 'a phone limited to other clients does not take the message');
    check(($next($t6)['message']['id'] ?? '') === $m, 'a phone open to all clients takes it');
    $sent($m, $t6);

    q('UPDATE clients SET phones_restricted = 1 WHERE id = ?', [$dist]);  // client: only phone 5
    q('INSERT INTO client_devices (client_id, device_id) VALUES (?, ?)', [$dist, $p5]);
    $m = enqueue($dist, '+351910000004', 'b', '', '', '', 0);
    check($next($t6)['message'] === null, 'a client limited to phone 5 is not served by phone 6');
    check(($next($t5)['message']['id'] ?? '') === $m, 'phone 5 (linked both ways) takes it');
    $sent($m, $t5);
    q('UPDATE devices SET active = 0 WHERE id = ?', [$p5]);
    check(isset(stranded_clients()[$dist]), 'a client whose only phone is suspended is flagged as having no phone');
    q('UPDATE devices SET active = 1, clients_restricted = 0 WHERE id = ?', [$p5]);
    q('UPDATE clients SET phones_restricted = 0 WHERE id = ?', [$dist]);
    q('DELETE FROM client_devices');

    q('UPDATE devices SET priority = 2, backup_delay = 60 WHERE id = ?', [$p6]);
    q('UPDATE devices SET active = 0 WHERE id = ?', [$p5]);              // main phone off: only the backup is left
    $m = enqueue($dist, '+351910000004', 'c', '', '', '', 0);
    $j = $next($t6);
    check($j['message'] === null && $j['retry_after'] > 0, 'a backup phone leaves a new message alone');
    q('UPDATE messages SET created_at = ? WHERE uid = ?', [time() - 61, $m]);
    check(($next($t6)['message']['id'] ?? '') === $m, '…and sends it once it waited the backup delay');
    $sent($m, $t6);
    q('UPDATE devices SET active = 1 WHERE id = ?', [$p5]);
    q('UPDATE devices SET priority = 1 WHERE id = ?', [$p6]);

    $m = enqueue(0, '+351912345678', 'pinned', 'admin', '', '', 0, 'admin', $p5);
    check($next($t6)['message'] === null, 'a message sent from a phone\'s page is not taken by another phone');
    check(($next($t5)['message']['id'] ?? '') === $m, '…only by that phone');
    $sent($m, $t5);
    $m = enqueue(0, '+351912345678', 'any', 'admin', '', '', 0, 'admin');
    check(($next($t6)['message']['id'] ?? '') === $m, 'a dashboard message (no client) goes through any phone');
    $sent($m, $t6);

    set_setting('distribution', 'balanced');
    $next($t5);
    $next($t6);                                                          // both online now
    $share = fn(int $id) => phone_share(row('SELECT * FROM devices WHERE id = ?', [$id]));
    [$busy, $idle] = $share($p5) >= $share($p6) ? [[$p5, $t5], [$p6, $t6]] : [[$p6, $t6], [$p5, $t5]];
    $m = enqueue($dist, '+351910000004', 'd', '', '', '', 0);
    check($next($busy[1])['message'] === null, 'balanced: the phone with the larger share gives way');
    check(($next($idle[1])['message']['id'] ?? '') === $m, 'balanced: the phone with the smaller share sends');
    $sent($m, $idle[1]);
    q('UPDATE devices SET weight = 10 WHERE id = ?', [$busy[0]]);
    $m = enqueue($dist, '+351910000004', 'e', '', '', '', 0);
    check($next($idle[1])['message'] === null && ($next($busy[1])['message']['id'] ?? '') === $m,
        'balanced: weight 10 makes the busier phone the one to send');
    $sent($m, $busy[1]);
    q('UPDATE devices SET weight = 1 WHERE id = ?', [$busy[0]]);
    $m = enqueue($dist, '+351910000004', 'f', '', '', '', 0);
    q('UPDATE messages SET created_at = ? WHERE uid = ?', [time() - 30, $m]);
    $hi = $share($p5) >= $share($p6) ? $t5 : $t6;
    check(($next($hi)['message']['id'] ?? '') === $m, 'balanced: a message that waited over 20 s goes to whoever asks');
    $sent($m, $hi);

    [$c, $b] = $admin('GET', "$base/admin");
    check(str_contains($b, '<option value="balanced" selected>') && str_contains($b, 'Serves'), 'dashboard shows the distribution mode');
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'distribution', 'mode' => 'first']);
    check(distribution_mode() === 'first', 'dashboard switches the distribution mode');
    $slug5 = val('SELECT slug FROM devices WHERE id = ?', [$p5]);
    [$c, $b] = $admin('GET', "$base/admin/phones/$slug5");
    check(str_contains($b, 'Only these clients') && str_contains($b, 'name="links[]" value="' . $dist . '"'),
        'phone page lists the clients to tick');
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'device_save', 'id' => $p5, 'alias' => '',
        'limit_hour' => 0, 'limit_day' => 0, 'limit_week' => 0, 'limit_month' => 0, 'min_interval' => 0,
        'window_start' => '', 'window_end' => '', 'restricted' => '1', 'links' => [$dist], 'priority' => '2',
        'backup_delay' => 30, 'weight' => 3]);
    $d5 = row('SELECT * FROM devices WHERE id = ?', [$p5]);
    check((int) $d5['clients_restricted'] === 1 && (int) $d5['priority'] === 2 && (int) $d5['backup_delay'] === 30
        && (int) $d5['weight'] === 3 && linked_ids('device_id', $p5) === [$dist], 'phone page saves clients, role and weight');
    [$c, $b] = $admin('GET', "$base/admin/clients/dist");
    check(preg_match('/name="links\[\]" value="' . $p5 . '" checked/', $b) === 1, '…and the client page shows the same link ticked');
    // Client page: only the phones that accept the client (all clients, or this one ticked), as the page loads.
    q('UPDATE devices SET clients_restricted = 1 WHERE id = ?', [$p6]);
    $page = $admin('GET', "$base/admin/clients/dist")[1];
    check(str_contains($page, 'name="links[]" value="' . $p5 . '"') && !str_contains($page, 'name="links[]" value="' . $p6 . '"'),
        'client page lists only the phones that accept the client');
    q('UPDATE devices SET clients_restricted = 0 WHERE id = ?', [$p6]);
    check(!str_contains($admin('GET', "$base/admin/phones/" . val('SELECT slug FROM devices WHERE id = ?', [$p5]))[1], 'ticking it here does that too'),
        'phone page has no note under Clients');
    q('UPDATE clients SET active = 0 WHERE id = ?', [$dist]);
    check(str_contains($admin('GET', "$base/admin/clients/dist")[1], '<button form="client-toggle" class="go">Resume</button>'), 'Resume is green');
    q('UPDATE clients SET active = 1 WHERE id = ?', [$dist]);
    q('UPDATE devices SET active = 0');
    $wasActive = (int) val('SELECT active FROM devices WHERE id = ?', [$p5]);
    q('UPDATE devices SET paused = 1, active = 1 WHERE id = ?', [$p5]);
    check(str_contains($admin('GET', "$base/admin")[1], '<span class="st paused"'), 'a phone paused in the app shows a "paused" chip');
    q('UPDATE devices SET paused = 0, active = ? WHERE id = ?', [$wasActive, $p5]);
    $dash = $admin('GET', "$base/admin")[1];
    $nDev = (int) val('SELECT COUNT(*) FROM devices');
    $nCli = (int) val('SELECT COUNT(*) FROM clients');
    check(substr_count($dash, '<span class="st failed">suspended</span>') === $nDev
        && substr_count($dash, '<span class="st failed" title="No active phone can send this client&#039;s messages">no phone</span>') === $nCli
        && substr_count($dash, '<tr class="inactive">') === $nDev + $nCli,
        'suspended phones and clients no phone can serve are faded, with a red chip');
    q('UPDATE devices SET active = 1');
    check(!str_contains($b, '<h2>Access</h2>') && str_contains($b, '<button form="client-reset">Reset password</button>')
        && str_contains($b, '<button form="client-delete" class="danger">Delete client</button>') && !str_contains($b, '<h2>Delete client</h2>')
        && str_contains($b, 'data-confirm-check="I understand') && strpos($b, 'data-fold="client.phones"') < strpos($b, 'data-fold="client.limits"')
        && str_contains($b, 'id="csform"') && str_contains($b, 'history?client=dist"')
        && str_contains($b, '<button form="client-toggle" class="danger">Suspend</button>') && str_contains($b, 'id="client-reset" hidden data-confirm=')
        && substr_count($b, '<form') === substr_count($b, '</form>'), 'client card holds Reset password and Suspend; no Access card');
    $own = (int) val("SELECT COUNT(*) FROM messages WHERE status = 'failed' AND client_id = ?", [$dist]);
    check(str_contains($b, 'data-live="stats"') && str_contains($b, "<b>$own</b><span>Failed</span>")
        && str_contains($b, 'history?status=failed&amp;client=dist'), 'client page counts only its own messages, linked to its history');
    [$c, $b] = $admin('GET', "$base/admin/live?client=dist");
    $j = json_decode($b, true);
    check(is_array($j) && array_keys($j) === ['stats', 'messages', 'sum_client_main', 'sum_client_phones', 'sum_client_limits']
        && str_starts_with($j['sum_client_main'], 'active · username <code>dist</code>')
        && str_contains($j['stats'], "<b>$own</b><span>Failed</span>") && $j['sum_client_phones'] === 'any phone',
        'its counters and latest messages are kept live too');

    // Edit pages save by themselves: background requests get JSON.
    $ajax = function (array $form) use ($base, $jar): array {
        $ch = curl_init("$base/admin");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_POSTFIELDS => http_build_query($form), CURLOPT_HTTPHEADER => ['X-Requested-With: fetch']]);
        $body = (string) curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$code, json_decode($body, true)];
    };
    [$c, $b] = $admin('GET', "$base/admin/phones/$slug5");
    check(str_contains($b, 'data-autosave') && !str_contains($b, '<button>Save</button>'), 'edit page saves by itself (no Save button)');
    $base5 = ['csrf' => $csrfOf($b), 'action' => 'device_save', 'id' => $p5, 'limit_hour' => 0, 'limit_day' => 0,
        'limit_week' => 0, 'limit_month' => 0, 'min_interval' => 0, 'window_start' => '', 'window_end' => '',
        'restricted' => '0', 'priority' => '1', 'backup_delay' => 60, 'weight' => 1];
    [$c, $j] = $ajax(['alias' => 'Kitchen phone'] + $base5);
    check($c === 200 && $j['ok'] === true && $j['address'] === '/admin/phones/kitchen-phone' && $j['heading'] === 'Phone: Kitchen phone',
        'a background save answers with the new address and title');
    // A form on the page still holds the old address (alias changed since): the server goes to the current one.
    $location = function (array $form) use ($base, $jar): string {
        $ch = curl_init("$base/admin");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar, CURLOPT_POSTFIELDS => http_build_query($form)]);
        $raw = (string) curl_exec($ch);
        curl_close($ch);
        return preg_match('/^Location: (\S+)/mi', $raw, $mm) ? $mm[1] : '';
    };
    $stale = ['csrf' => $base5['csrf'], 'id' => $p5, 'back' => '/admin/phones/old-address'];
    check($location(['action' => 'device_toggle'] + $stale) === '/admin/phones/kitchen-phone'
        && (int) val('SELECT active FROM devices WHERE id = ?', [$p5]) === 0
        && $location(['action' => 'device_toggle'] + $stale) === '/admin/phones/kitchen-phone'
        && (int) val('SELECT active FROM devices WHERE id = ?', [$p5]) === 1,
        'Suspend/Resume after an alias change go to the phone\'s current address');
    check($location(['action' => 'phone_send', 'to' => '+351912000009', 'text' => 'x'] + $stale) === '/admin/phones/kitchen-phone',
        '…and so does sending from the phone\'s page');
    q("DELETE FROM messages WHERE to_number = '+351912000009'");
    check((int) val('SELECT clients_restricted FROM devices WHERE id = ?', [$p5]) === 0 && linked_ids('device_id', $p5) === [$dist],
        '"All clients" (boxes off, none sent) keeps the links the other side relies on');
    [$c, $b] = $admin('GET', "$base/admin/phones/kitchen-phone");
    check(preg_match('/name="links\[\]" value="' . $dist . '" checked disabled/', $b) === 1, '…and shows them ticked but off');
    $mine = (int) val("SELECT COUNT(*) FROM messages WHERE status = 'delivered' AND device_id = ?", [$p5]);
    check(str_contains($b, 'data-live="stats"') && str_contains($b, "<b>$mine</b><span>Delivered</span>")
        && str_contains($b, 'history?status=delivered&amp;phone=kitchen-phone'), 'phone page counts only its own messages, linked to its history');
    [$c, $b] = $admin('GET', "$base/admin/live?phone=kitchen-phone");
    $j = json_decode($b, true);
    check(is_array($j) && array_keys($j) === ['stats', 'messages', 'sum_phone_main', 'sum_phone_clients', 'sum_phone_limits', 'sum_phone_sharing']
        && str_starts_with($j['sum_phone_main'], 'active · ')
        && $j['sum_phone_clients'] === 'all clients' && str_starts_with($j['sum_phone_sharing'], 'main · weight')
        && str_contains($b, 'data-live="sum_phone_limits"') === false && str_contains($j['stats'], "<b>$mine</b><span>Delivered</span>")
        && str_contains($j['messages'], 'pinned') === false && str_contains($j['messages'], '<table>'),
        'its counters and latest messages are kept live too');
    [$c, $b] = $admin('GET', "$base/admin/history?phone=kitchen-phone");
    $n5 = (int) val('SELECT COUNT(*) FROM messages WHERE device_id = ?', [$p5]);
    check(str_contains($b, '<option value="kitchen-phone" selected>') && str_contains($b, $n5 . ' message'), 'history filters by phone');

    // Dashboard: order of the cards, username from the name, pairing code and distribution in the background.
    [$c, $b] = $admin('GET', "$base/admin");
    check(strpos($b, '<h2>Phones') < strpos($b, '<h2>Clients') && strpos($b, '<h2>Clients') < strpos($b, '<h2>Send a test')
        && str_contains($b, 'id="livetoggle"') && !str_contains($b, '<button class="plain">Save</button>'), 'dashboard: Phones, Clients, then Send a test');
    $tok = $csrfOf($b);
    $admin('POST', "$base/admin", ['csrf' => $tok, 'action' => 'client_add', 'name' => 'Câmara Municipal de Évora', 'username' => '', 'username_auto' => '1']);
    $admin('POST', "$base/admin", ['csrf' => $tok, 'action' => 'client_add', 'name' => 'Câmara Municipal de Évora', 'username' => 'camara-municipal-de-evora', 'username_auto' => '1']);
    check(val("SELECT COUNT(*) FROM clients WHERE username IN ('camara-municipal-de-evora', 'camara-municipal-de-evora-2')") === 2,
        'username made from the name, kept unique');
    [$c, $j] = $ajax(['csrf' => $tok, 'action' => 'pair']);
    check($c === 200 && $j['ok'] && preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $j['data']['code'] ?? '') === 1, 'Pair a phone answers with the code');
    [$c, $j] = $ajax(['csrf' => $tok, 'action' => 'distribution', 'mode' => 'first']);
    check($c === 200 && $j['ok'] && distribution_mode() === 'first', 'distribution is saved when changed');

    // Sending from the admin pages.
    $admin('POST', "$base/admin", ['csrf' => $tok, 'action' => 'test', 'to' => '+351912000001', 'text' => 'dash']);
    $admin('POST', "$base/admin", ['csrf' => $tok, 'action' => 'client_send', 'id' => $dist, 'to' => '+351912000002', 'text' => 'cli']);
    $admin('POST', "$base/admin", ['csrf' => $tok, 'action' => 'phone_send', 'id' => $p5, 'to' => '+351912000003', 'text' => 'pho']);
    $r = fn(string $to) => row('SELECT client_id, origin, pin_device_id FROM messages WHERE to_number = ?', [$to]);
    check($r('+351912000001') == ['client_id' => 0, 'origin' => 'admin', 'pin_device_id' => null]
        && $r('+351912000002') == ['client_id' => $dist, 'origin' => 'admin', 'pin_device_id' => null]
        && $r('+351912000003') == ['client_id' => 0, 'origin' => 'admin', 'pin_device_id' => $p5],
        'dashboard sends as admin, a client page as the client, a phone page through that phone');
    [$c, $b] = $admin('GET', "$base/admin");
    check(preg_match('#<td class="nowrap">\+351912000001</td><td>admin</td>#', $b) === 1
        && preg_match('#\+351912000002</td><td>dist<small class="sub">via admin</small>#', $b) === 1, 'latest messages show admin and “via admin”');
    [$c, $b] = $admin('GET', "$base/admin/history?client=%3Aadmin");
    check(str_contains($b, '+351912000001') && !str_contains($b, '+351912000002'), 'history filters the admin messages');
    [$c, $b] = $admin('GET', "$base/admin/live?phone=kitchen-phone");
    check(str_contains(json_decode($b, true)['messages'], '+351912000003'), 'a phone page lists the messages waiting for it');
    q("DELETE FROM messages WHERE to_number IN ('+351912000001', '+351912000002', '+351912000003')");
    [$c, $j] = $ajax(['alias' => 'Kitchen phone', 'window_start' => '08:00'] + $base5);
    check($c === 200 && $j['ok'] === false && str_contains($j['message'], 'needs both times'), 'an invalid change is refused with its reason');
    [$c, $j] = $ajax(['csrf' => 'old'] + $base5);
    check($c === 409 && str_contains($j['message'], 'reload'), 'an expired page is told to reload');

    q('DELETE FROM client_devices');
    q('UPDATE devices SET active = 1, clients_restricted = 0, priority = 1');

    echo "Changing the admin password\n";
    $jarB = "$dir/cookies-b.txt";
    $other = function (string $method, string $url, ?array $form = null) use ($jarB): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jarB, CURLOPT_COOKIEFILE => $jarB,
            CURLOPT_CUSTOMREQUEST => $method]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $body = (string) curl_exec($ch);
        curl_close($ch);
        return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
    };
    $other('POST', "$base/admin", ['username' => 'admin', 'password' => $adminPw]);
    [$c, $b] = $other('GET', "$base/admin");
    check(str_contains($b, 'Admin password'), 'a second browser signs in');
    [$c, $b] = $admin('GET', "$base/admin/password");
    check(str_contains($b, 'Generate a new password') && str_contains($b, 'data-confirm=') && str_contains($b, '<h2 id="confirmdlg-t">LMG-smsBridge</h2>'),
        'password page asks first, in the page\'s own LMG-smsBridge dialog');
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'pw_generate']);
    [$c, $b] = $admin('GET', "$base/admin/password");
    $newPw = $pwOf($b);
    check(strlen($newPw) === 24 && $newPw !== $adminPw && password_verify($adminPw, admin_hash()),
        'new password shown; the old one stays in use until confirmed');
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'pw_cancel']);
    check(password_verify($adminPw, admin_hash()), 'cancel keeps the old password');
    [$c, $b] = $admin('GET', "$base/admin/password");
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'pw_generate']);
    [$c, $b] = $admin('GET', "$base/admin/password");
    $newPw = $pwOf($b);
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'pw_confirm']);
    [$c, $b] = $admin('GET', "$base/admin");
    check(password_verify($newPw, admin_hash()) && str_contains($b, 'now in use'), '"I have copied the password" makes it the password');
    [$c, $b] = $other('GET', "$base/admin");
    check(str_contains($b, 'type="password"'), 'the other browser was signed out');
    $adminPw = $newPw;

    echo "Lockout after failed sign-ins\n";
    q('UPDATE devices SET active = 0 WHERE id = ?', [$d2]);
    $before = (int) val("SELECT COUNT(*) FROM auth_failures WHERE scope = 'device'");
    [$c, , $j] = http('POST', "$base/device/v1/next", [], $tok2b);
    check($c === 403 && $j['error'] === 'phone suspended'
        && (int) val("SELECT COUNT(*) FROM auth_failures WHERE scope = 'device'") === $before,
        'suspended phone gets 403 and it does not count as a failure');
    q('UPDATE devices SET active = 1 WHERE id = ?', [$d2]);

    for ($i = 0; $i < 5; $i++) {
        http('GET', "$base/cgi-bin/sendsms?username=myapp&password=wrong&to=%2B351912345678&text=x");
    }
    [$c, $b, , $h] = http('GET', "$base/cgi-bin/sendsms?username=myapp&password=secret-1&to=%2B351912345678&text=x");
    check($c === 429 && str_contains($b, 'Too many failed attempts') && str_contains($h, 'Retry-After:'),
        '5 wrong client passwords lock the address, even for the right one (429)');
    [$c] = http('POST', "$base/api/v1/messages", ['to' => '+351913000000', 'text' => 'x'], $auth);
    check($c === 429, 'the lock covers the JSON API too');
    [$c, , $j] = http('POST', "$base/device/v1/next", [], $tok2b);
    check($c === 200, 'phones are locked separately (still served)');
    [$c, $b] = $admin('GET', "$base/admin");
    check(str_contains($b, 'Locked addresses') && str_contains($b, 'Client API'), 'dashboard lists the locked address');
    preg_match('/name="csrf" value="([0-9a-f]+)"/', $b, $mm);
    $admin('POST', "$base/admin", ['csrf' => $mm[1] ?? '', 'action' => 'unlock', 'scope' => 'client', 'ip' => '127.0.0.1']);
    [$c] = http('GET', "$base/cgi-bin/sendsms?username=myapp&password=secret-1&to=%2B351912345678&text=x");
    check($c === 202, 'Unlock in the dashboard lets the client in again');

    [$c, $b] = http('GET', "$base/");
    check($c === 200 && str_contains($b, 'An SMS gateway of your own') && str_contains($b, 'href="/admin"')
        && str_contains($b, 'href="/docs"') && str_contains($b, 'LMG-smsBridge ' . VERSION), 'the root shows the welcome page');

    echo "Client page\n";
    q('INSERT INTO clients (name, username, password_hash, created_at) VALUES (?, ?, ?, ?)',
        ['Portal Co', 'portalco', password_hash('portal-pw', PASSWORD_DEFAULT), time()]);
    $pc = row("SELECT * FROM clients WHERE username = 'portalco'");
    enqueue((int) $pc['id'], '+351910000001', 'mine', '', '', '', 0);
    $jarC = "$dir/cookies-client.txt";
    $client = function (string $method, string $url, ?array $form = null) use ($jarC): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jarC, CURLOPT_COOKIEFILE => $jarC,
            CURLOPT_CUSTOMREQUEST => $method]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $body = (string) curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$code, $body];
    };
    [$c, $b] = $client('POST', "$base/admin", ['username' => 'portalco', 'password' => 'wrong']);
    check($c === 200 && str_contains($b, 'Wrong username or password'), 'client: wrong password stays on sign-in');
    [$c] = $client('POST', "$base/admin", ['username' => 'PortalCo ', 'password' => 'portal-pw']);
    check($c === 302, 'client signs in with its username and password');
    [$c, $b] = $client('GET', "$base/admin");
    check($c === 200 && str_contains($b, 'Portal Co') && str_contains($b, '+351910000001') && !str_contains($b, '+351912345678')
        && !str_contains($b, 'Pair a phone') && !str_contains($b, '>Client<'), 'client sees only its own messages, no admin parts');
    [$c] = $client('GET', "$base/admin/history");
    [$c2, $b2] = $client('GET', "$base/admin/clients/myapp");
    check($c === 302 && $c2 === 302 && !str_contains($b2, 'MyApp'), 'client cannot open admin pages');
    $csrfC = $csrfOf($b);
    $before = (int) val('SELECT COUNT(*) FROM clients');
    $client('POST', "$base/admin", ['csrf' => $csrfC, 'action' => 'client_add', 'name' => 'Evil', 'username' => 'evil']);
    $client('POST', "$base/admin", ['csrf' => $csrfC, 'action' => 'send', 'to' => '+351910000002', 'text' => 'from page', 'id' => 1]);
    $sent = row("SELECT * FROM messages WHERE to_number = '+351910000002'");
    check((int) val('SELECT COUNT(*) FROM clients') === $before && $sent !== null && (int) $sent['client_id'] === (int) $pc['id']
        && $sent['origin'] === 'portal', 'client sends only as itself; admin actions do nothing');
    [$c, $b] = $client('GET', "$base/admin");
    check(str_contains($b, 'Gateway settings') && str_contains($b, "$base/api/v1/messages") && str_contains($b, "$base/cgi-bin/sendsms")
        && str_contains($b, '<code>portalco</code>') && !str_contains($b, 'portal-pw'), 'client page shows its gateway settings, never the password');
    [$c, $b] = $client('GET', "$base/admin/live");
    $j = json_decode($b, true);
    check($c === 200 && str_contains($j['messages'] ?? '', '+351910000002') && !str_contains($j['messages'] ?? '', '+351912345678'),
        'client live update has only its messages');
    [$c, $b] = $client('GET', "$base/admin?status=queued&to=0002");
    check(str_contains($b, '+351910000002') && !str_contains($b, '+351910000001'), 'client filters its history');
    q('UPDATE clients SET password_hash = ? WHERE id = ?', [password_hash('new-pw', PASSWORD_DEFAULT), $pc['id']]);
    [$c, $b] = $client('GET', "$base/admin");
    check(str_contains($b, 'type="password"') && !str_contains($b, '+351910000001'), 'a password reset signs the client out');
    q('UPDATE clients SET active = 0 WHERE id = ?', [$pc['id']]);
    [$c, $b] = $client('POST', "$base/admin", ['username' => 'portalco', 'password' => 'new-pw']);
    check($c === 200 && str_contains($b, 'Wrong username or password'), 'a suspended client cannot sign in');
    [$c, $b] = $client('POST', "$base/admin", ['password' => $adminPw]);
    check($c === 200 && !str_contains($b, 'Phones'), 'admin password without the username "admin" does not sign in');
    [$c, $b] = $admin('GET', "$base/admin");
    $csrfA = $csrfOf($b);
    $n = (int) val('SELECT COUNT(*) FROM clients');
    $admin('POST', "$base/admin", ['csrf' => $csrfA, 'action' => 'client_add', 'name' => 'X', 'username' => 'Admin']);
    $admin('POST', "$base/admin", ['csrf' => $csrfA, 'action' => 'client_add', 'name' => 'Admin', 'username_auto' => '1']);
    check((int) val('SELECT COUNT(*) FROM clients') === $n + 1 && !val("SELECT COUNT(*) FROM clients WHERE username = 'admin'")
        && val("SELECT COUNT(*) FROM clients WHERE username = 'admin-2'"), 'the username "admin" is reserved for the administrator');
    q("DELETE FROM auth_failures WHERE scope = 'admin'");

    echo "Incoming SMS\n";
    q('UPDATE devices SET active = 1');
    [$pIn, $tIn] = $pairPhone('phone-in');
    q('INSERT INTO clients (name, username, password_hash, created_at) VALUES (?, ?, ?, ?)',
        ['In App', 'inapp', password_hash('in-pw', PASSWORD_DEFAULT), time()]);
    $inapp = (int) db()->lastInsertId();
    $sent = function (string $to, int $client, string $status = 'sent') use ($pIn): string {
        $uid = enqueue($client, $to, 'hello', '', '', '', 0);
        q('UPDATE messages SET status = ?, device_id = ?, sent_at = ? WHERE uid = ?', [$status, $pIn, time() - 60, $uid]);
        return $uid;
    };
    $replyTo = $sent('+351916000001', $inapp);
    $sent('+351916000002', $inapp, 'failed');
    $adminMsg = $sent('+351916000003', 0);
    $inbound = fn(array $msgs, array $tok) => http('POST', "$base/device/v1/inbound", ['messages' => $msgs], $tok);
    $one = fn(string $id, string $from, string $text, string $e164 = '') => ['id' => $id, 'from' => $from, 'from_e164' => $e164,
        'text' => $text, 'received_at' => time(), 'parts' => 1, 'sim' => 1];
    [$c, , $j] = $inbound([$one('in-1', '916000001', 'OK, thanks', '+351916000001'), $one('in-2', '00351916000009', 'Who is this?'),
        $one('in-3', 'MEO', 'Saldo baixo: carregue o seu cartao'), $one('in-4', '+351916000002', 'Hm?'),
        $one('in-5', '+351916000003', 'Test reply'), $one('in-1', '916000001', 'OK, thanks', '+351916000001')], $tIn);
    $in = fn(string $uid) => row('SELECT * FROM inbound_messages WHERE uid = ?', [$uid]);
    check($c === 200 && $j['accepted'] === ['in-1', 'in-2', 'in-3', 'in-4', 'in-5', 'in-1'] && $j['inbound'] === true
        && (int) val('SELECT COUNT(*) FROM inbound_messages') === 5, 'phone forwards incoming SMS; a repeated id is accepted once');
    check($in('in-1')['kind'] === 'reply' && (int) $in('in-1')['client_id'] === $inapp && $in('in-1')['in_reply_to'] === $replyTo
        && $in('in-1')['sender'] === '+351916000001' && $in('in-1')['sender_raw'] === '916000001',
        'a reply links to the client of the last message sent to that number by that phone');
    check($in('in-2')['kind'] === 'unassigned' && $in('in-2')['sender'] === '+351916000009', 'unknown number → unassigned (00 → +)');
    check($in('in-3')['kind'] === 'sim' && $in('in-3')['client_id'] === null, 'named sender → SIM message');
    check($in('in-4')['kind'] === 'unassigned', 'a failed message is not answered: unassigned');
    check($in('in-5')['kind'] === 'reply' && $in('in-5')['client_id'] === null && $in('in-5')['in_reply_to'] === $adminMsg
        && $in('in-5')['delivery_status'] === 'none', 'a reply to a message the administrator sent → reply to admin, no client');
    check($in('in-1')['delivery_status'] === 'none' && unseal($in('in-1')['text']) === 'OK, thanks'
        && str_starts_with($in('in-1')['text'], 'enc1:'),
        'client without a delivery way: kept for its page, text still there');
    [$c, , $j] = $inbound(array_fill(0, 51, $one('x', '+351916000001', 'x')), $tIn);
    check($c === 400, 'more than 50 messages in one call → 400');
    [, , $j] = http('POST', "$base/device/v1/hello", ['name' => 'phone-in'], $tIn);
    check(($j['inbound'] ?? null) === true, 'hello tells the phone that forwarding is on');

    // Delivery: webhook (signed) and Kannel style, then a failing webhook that is retried.
    @unlink($sink);
    q("UPDATE clients SET in_webhook_url = ?, in_webhook_secret = 'shh', in_kannel_url = ? WHERE id = ?",
        ["http://127.0.0.1:$sinkPort/in", "http://127.0.0.1:$sinkPort/mo?from=%p&text=%b&id=%I", $inapp]);
    $inbound([$one('in-6', '+351916000001', 'Can I change the time?')], $tIn);
    run_inbound();   // the server also delivers right after answering the phone
    $log = is_file($sink) ? file_get_contents($sink) : '';
    preg_match('#POST /in (\{.*\}) sig=sha256=([0-9a-f]+) ts=(\d+)#', $log, $mm);
    check(isset($mm[1]) && json_decode($mm[1], true)['text'] === 'Can I change the time?' && json_decode($mm[1], true)['in_reply_to'] === $replyTo
        && hash_equals(hash_hmac('sha256', $mm[3] . '.' . $mm[1], 'shh'), $mm[2]), 'webhook gets the JSON, signed with the secret and timestamp');
    check(str_contains($log, 'GET /mo?from=%2B351916000001&text=Can%20I%20change%20the%20time%3F&id=in-6'), 'Kannel-style URL gets %p %b %I');
    check($in('in-6')['delivery_status'] === 'delivered', 'delivered after both answered 200');
    q("UPDATE clients SET in_webhook_url = ?, in_kannel_url = '' WHERE id = ?", ["http://127.0.0.1:$sinkPort/fail", $inapp]);
    $inbound([$one('in-7', '+351916000001', 'Hello?')], $tIn);
    run_inbound();
    $m7 = $in('in-7');
    check($m7['delivery_status'] === 'retrying' && (int) $m7['attempts'] === 1 && (int) $m7['next_attempt_at'] >= time() + 55
        && str_contains($m7['last_error'], 'HTTP 500'), 'webhook error → retried after 1 minute');
    q('UPDATE inbound_messages SET created_at = ?, next_attempt_at = 0, attempts = 6 WHERE uid = ?', [time() - 3 * 86400, 'in-7']);
    run_inbound();
    check($in('in-7')['delivery_status'] === 'failed', 'after 3 days of failures → not delivered');

    // Pull API.
    q("UPDATE clients SET in_webhook_url = '', in_pull = 1 WHERE id = ?", [$inapp]);
    $inbound([$one('in-8', '+351916000001', 'Pulled')], $tIn);
    $inAuth = ['Authorization: Basic ' . base64_encode('inapp:in-pw')];
    $seq = (int) $in('in-7')['id'];
    [$c, , $j] = http('GET', "$base/api/v1/inbound?after=$seq", null, $inAuth);
    check($c === 200 && count($j['messages']) === 1 && $j['messages'][0]['id'] === 'in-8' && $j['messages'][0]['type'] === 'reply'
        && $j['next_after'] === (int) $in('in-8')['id'] && $in('in-8')['delivery_status'] === 'waiting', 'pull API lists what came after');
    [$c, , $j] = http('GET', "$base/api/v1/inbound", null, ['Authorization: Basic ' . base64_encode('myapp:secret-1')]);
    check($c === 200 && $j['messages'] === [], 'pull API shows only the client\'s own messages');
    [$c, , $j] = http('POST', "$base/api/v1/inbound/ack", ['ids' => ['in-8', 'in-2']], $inAuth);
    check($c === 200 && $j['acknowledged'] === 1 && $in('in-8')['delivery_status'] === 'delivered', 'ack marks them delivered');

    // Opt-out and opt-in.
    [, , $j] = http('POST', "$base/api/v1/messages", ['to' => '+351916000001', 'text' => 'Reminder',
        'callback_url' => "http://127.0.0.1:$sinkPort/stop"], $inAuth);
    $waiting = $j['messages'][0]['id'] ?? '';
    @unlink($sink);
    $inbound([$one('in-9', '+351916000001', ' Stop! ')], $tIn);
    check($in('in-9')['kind'] === 'opt_out' && opted_out($inapp, '+351916000001'), 'STOP puts the number on the client\'s opt-out list');
    $mw = row('SELECT * FROM messages WHERE uid = ?', [$waiting]);
    check($mw['status'] === 'failed' && $mw['error'] === OPTED_OUT_ERROR, 'STOP fails what the client still had queued for that number');
    run_callbacks();
    check(str_contains((string) @file_get_contents($sink), '"status":"failed"'), 'and the client is told by its callback');
    // Opted out by another way while a message waited (e.g. accepted just before): the queue checks again.
    $late = enqueue($inapp, '+351916000004', 'late', '', '', '', 0);
    q('INSERT INTO opt_outs (client_id, number, created_at, source) VALUES (?, ?, ?, ?)', [$inapp, '+351916000004', time(), 'test']);
    $held = array_column(q("SELECT id FROM messages WHERE status = 'queued' AND uid <> ?", [$late])->fetchAll(), 'id');
    q("UPDATE messages SET status = 'held' WHERE status = 'queued' AND uid <> ?", [$late]);
    [$c, , $j] = http('POST', "$base/device/v1/next", [], $tIn);
    $ml = row('SELECT * FROM messages WHERE uid = ?', [$late]);
    check($c === 200 && empty($j['message']) && $ml['status'] === 'failed' && $ml['error'] === OPTED_OUT_ERROR,
        'a queued message to an opted-out number is never handed to a phone');
    if ($held) {
        q("UPDATE messages SET status = 'queued' WHERE id IN (" . implode(',', array_map('intval', $held)) . ')');
    }
    [$c, , $j] = http('POST', "$base/api/v1/messages", ['to' => '+351916000001', 'text' => 'x'], $inAuth);
    check($c === 400 && str_contains($j['error'], 'opted out') && $j['opted_out'] === ['+351916000001'], 'JSON API refuses an opted-out number');
    [$c, $b] = http('GET', "$base/cgi-bin/sendsms?username=inapp&password=in-pw&to=%2B351916000001&text=x");
    check($c === 400 && str_contains($b, 'opted out'), 'Kannel interface refuses it too');
    [$c] = http('POST', "$base/api/v1/messages", ['to' => '+351916000001', 'text' => 'x'], $auth);
    check($c === 202, 'another client may still write to that number');
    $inbound([$one('in-10', '+351916000001', 'Parar')], $tIn);
    $inbound([$one('in-11', '+351916000001', 'start')], $tIn);
    check($in('in-11')['kind'] === 'opt_in' && !opted_out($inapp, '+351916000001'), 'START removes it');

    // Automatic reply, once a day per number, through the same phone.
    q("UPDATE clients SET auto_reply = 'We do not read replies here.' WHERE id = ?", [$inapp]);
    $inbound([$one('in-12', '+351916000001', 'Anyone?'), $one('in-13', '+351916000001', 'Hello??')], $tIn);
    $autos = q("SELECT * FROM messages WHERE client_id = ? AND origin = 'auto'", [$inapp])->fetchAll();
    check(count($autos) === 1 && (int) $autos[0]['pin_device_id'] === $pIn && $autos[0]['to_number'] === '+351916000001',
        'automatic reply: once per number per day, pinned to the phone that received');
    q("UPDATE clients SET auto_reply = '' WHERE id = ?", [$inapp]);

    // A phone shared by two clients that both wrote to the same number.
    $myappId = (int) val("SELECT id FROM clients WHERE username = 'myapp'");
    $sent('+351916000020', $inapp);
    $sent('+351916000020', $myappId);
    $inbound([$one('sh-1', '+351916000020', 'Which one of you is this?')], $tIn);
    check($in('sh-1')['kind'] === 'unassigned' && $in('sh-1')['client_id'] === null,
        'shared phone, both clients wrote to the number: the reply stays unassigned');
    $inbound([$one('sh-2', '+351916000020', 'STOP')], $tIn);
    check($in('sh-2')['kind'] === 'opt_out' && $in('sh-2')['client_id'] === null
        && opted_out($inapp, '+351916000020') && opted_out($myappId, '+351916000020'), 'a STOP from it opts out of both clients');
    $inbound([$one('sh-3', '+351916000020', 'START')], $tIn);
    check($in('sh-3')['kind'] === 'unassigned' && opted_out($inapp, '+351916000020') && opted_out($myappId, '+351916000020'),
        'a START from it opts in to neither');
    [$c, $b] = $admin('GET', "$base/admin/inbox");
    check(str_contains($b, 'opted out of myapp, inapp') && str_contains($b, 'one of myapp, inapp'),
        'the Inbox names the clients the message may belong to');
    $sent('+351916000021', $myappId);
    $inbound([$one('sh-4', '+351916000021', 'Fine')], $tIn);
    check($in('sh-4')['kind'] === 'reply' && (int) $in('sh-4')['client_id'] === $myappId, 'one client only: linked as before');

    // Switched off for this phone; private callback addresses.
    q('UPDATE devices SET inbound = 0 WHERE id = ?', [$pIn]);
    [$c, , $j] = $inbound([$one('in-off', '+351916000001', 'x')], $tIn);
    check($c === 200 && $j['inbound'] === false && $in('in-off') === null, 'forwarding off: accepted but not kept, phone told to stop');
    q('UPDATE devices SET inbound = 1 WHERE id = ?', [$pIn]);
    check(url_check('http://127.0.0.1:9/x', false)[0] !== null && url_check('http://10.1.2.3/', false)[0] !== null
        && url_check('ftp://example.com/', false)[0] === 'invalid URL' && url_check('http://127.0.0.1:9/x', true)[0] === null,
        'callbacks to private addresses are refused unless allowed');

    // Pages.
    [$c, $b] = $admin('GET', "$base/admin/inbox");
    check($c === 200 && str_contains($b, 'Inbox') && str_contains($b, '+35191•••••09') && str_contains($b, 'inbound_assign')
        && str_contains($b, 'not delivered'), 'admin inbox lists incoming messages, masked, with Assign');
    [$c, $b] = $admin('GET', "$base/admin/inbox?kind=sim");
    check(str_contains($b, 'Saldo baixo') && !str_contains($b, 'Who is this'), 'inbox filters by kind');
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'inbound_assign', 'id' => $in('in-2')['id'], 'client_id' => $inapp]);
    check($in('in-2')['kind'] === 'reply' && (int) $in('in-2')['client_id'] === $inapp, 'admin assigns an unassigned message');
    [$c, $b] = $admin('GET', "$base/admin/conversation?client=inapp&number=%2B351916000001");
    check($c === 200 && str_contains($b, 'bubble out') && str_contains($b, 'Can I change the time?'), 'conversation shows both directions');
    [$c, $b] = $admin('GET', "$base/admin/phones/phone-in");
    check(str_contains($b, 'SIM messages') && str_contains($b, '<mark>Saldo</mark>'), 'phone page shows SIM messages, credit words marked');
    [$c, $b] = $admin('GET', "$base/admin/clients/inapp");
    check(str_contains($b, 'Incoming messages') && str_contains($b, 'name="in_webhook_url"'), 'client page has the Incoming messages card');
    $jarI = "$dir/cookies-in.txt";
    $inPage = function (string $method, string $url, ?array $form = null) use ($jarI): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jarI, CURLOPT_COOKIEFILE => $jarI,
            CURLOPT_CUSTOMREQUEST => $method]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $body = (string) curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$code, $body];
    };
    $inPage('POST', "$base/admin", ['username' => 'inapp', 'password' => 'in-pw']);
    [$c, $b] = $inPage('GET', "$base/admin");
    check(substr_count($b, 'class="stats') === 1 && str_contains($b, '<span>Received</span>') && str_contains($b, '<span>Waiting</span>') && str_contains($b, 'Can I change the time?') && !str_contains($b, 'Saldo baixo')
        && !str_contains($b, 'Test reply') && str_contains($b, '/api/v1/inbound'), 'client page shows its incoming messages only, and the pull address');
    [$c, $b] = $inPage('GET', "$base/admin/conversation?number=%2B351916000001");
    check($c === 200 && str_contains($b, 'bubble in'), 'client opens its conversation with a number');
    [$c, $lb] = $inPage('GET', "$base/admin/live?conversation=1&number=%2B351916000001");
    check($c === 200 && str_contains(json_decode($lb, true)['chat'] ?? '', 'bubble in') && str_contains($b, 'data-live="chat"'),
        'the conversation updates by itself (live endpoint sends the chat)');
    [$c, $lb] = $admin('GET', "$base/admin/live?conversation=1&client=inapp&number=%2B351916000001");
    check(str_contains(json_decode($lb, true)['chat'] ?? '', 'Can I change the time?'), 'also in the admin');
    $inPage('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'send', 'to' => '+351916000001', 'text' => 'Yes, 11:00 is fine.',
        'pin' => $pIn, 'back' => '/admin/conversation?number=%2B351916000001']);
    $r = row("SELECT * FROM messages WHERE client_id = ? AND origin = 'portal' ORDER BY id DESC LIMIT 1", [$inapp]);
    check($r !== null && unseal($r['text']) === 'Yes, 11:00 is fine.' && (int) $r['pin_device_id'] === $pIn,
        'client replies in the conversation, through the phone the person writes to');
    [$c, $b] = $admin('GET', "$base/admin/conversation?client=inapp&number=%2B351916000001");
    check(str_contains($b, 'name="pin" value="' . $pIn . '"') && str_contains($b, 'client_send'), 'admin conversation has a reply box for that client and phone');
    $admin('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'client_send', 'id' => $inapp, 'to' => '+351916000001',
        'text' => 'From the admin', 'pin' => $pIn, 'back' => '/admin/conversation?client=inapp&number=%2B351916000001']);
    $r = row("SELECT * FROM messages WHERE client_id = ? AND origin = 'admin' ORDER BY id DESC LIMIT 1", [$inapp]);
    check($r !== null && (int) $r['pin_device_id'] === $pIn, 'admin replies as the client, through the same phone');

    // Retention.
    q('UPDATE clients SET text_days = 7 WHERE id = ?', [$inapp]);
    q('UPDATE inbound_messages SET received_at = ? WHERE uid = ?', [time() - 8 * 86400, 'in-6']);
    q("UPDATE inbound_messages SET created_at = ? WHERE uid IN ('in-4', 'in-5')", [time() - 8 * 86400]);
    purge_inbound();
    check($in('in-6')['text'] === null && $in('in-8')['text'] !== null && $in('in-4') === null && $in('in-3')['text'] !== null,
        'text erased after the client\'s days; unassigned deleted after 7 days; SIM messages kept');
    check($in('in-5') !== null, 'a reply to the administrator is not deleted with the unassigned ones');
    $old = enqueue($inapp, '+351916000001', 'old text', '', '', '', 0);
    q("UPDATE messages SET status = 'delivered', created_at = ? WHERE uid = ?", [time() - 8 * 86400, $old]);
    purge();
    check(val('SELECT text FROM messages WHERE uid = ?', [$old]) === null && val('SELECT id FROM messages WHERE uid = ?', [$old]) !== null,
        'sent text erased after the client\'s days; the message itself stays');
    q('UPDATE clients SET text_days = 0 WHERE id = ?', [$inapp]);
    $zero = enqueue($inapp, '+351916000001', 'gone', '', '', '', 0);
    set_status(row('SELECT * FROM messages WHERE uid = ?', [$zero]), 'failed', 'test');
    check(val('SELECT text FROM messages WHERE uid = ?', [$zero]) === null, 'a client with 0 days: text erased once final');

    // The client chooses the days on its own page.
    [$c, $b] = $inPage('GET', "$base/admin");
    $inPage('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'text_days', 'days' => 500]);
    check((int) val('SELECT text_days FROM clients WHERE id = ?', [$inapp]) === 500, 'client sets its text days on its page (no upper limit)');
    [$c, $b] = $inPage('GET', "$base/admin");
    $inPage('POST', "$base/admin", ['csrf' => $csrfOf($b), 'action' => 'text_days', 'days' => '']);
    [$c, $b] = $inPage('GET', "$base/admin");
    check((int) val('SELECT text_days FROM clients WHERE id = ?', [$inapp]) === -1 && str_contains($b, 'kept for ever'),
        'empty = text kept for ever');
    $forever = enqueue($inapp, '+351916000001', 'keep me', '', '', '', 0);
    q("UPDATE messages SET status = 'delivered', created_at = ? WHERE uid = ?", [time() - 400 * 86400, $forever]);
    purge();
    check(unseal(val('SELECT text FROM messages WHERE uid = ?', [$forever])) === 'keep me', 'kept for ever: neither text nor row is deleted');

    $jar2 = "$dir/cookies2.txt";
    $login = function (string $pw) use ($base, $jar2): array {
        $ch = curl_init("$base/admin");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar2, CURLOPT_COOKIEFILE => $jar2,
            CURLOPT_POSTFIELDS => http_build_query(['username' => 'admin', 'password' => $pw])]);
        $body = (string) curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$code, $body];
    };
    echo "What clients may queue, callbacks\n";
    [$c, , $j] = http('POST', "$base/api/v1/messages", ['to' => array_map(fn($i) => '+3519170' . sprintf('%05d', $i), range(1, 101)),
        'text' => 'x'], $auth);
    check($c === 400 && str_contains($j['error'] ?? '', 'at most 100'), 'more than max_recipients numbers in one request → 400');
    $plain = file_get_contents($cfgFile);
    q('INSERT INTO clients (name, username, password_hash, created_at) VALUES (?, ?, ?, ?)',
        ['Cap', 'capco', password_hash('cap-pw', PASSWORD_DEFAULT), time()]);
    file_put_contents($cfgFile, str_replace("'require_https' => false", "'require_https' => false, 'max_queued_per_client' => 2", $plain));
    $capAuth = ['Authorization: Basic ' . base64_encode('capco:cap-pw')];
    [$c] = http('POST', "$base/api/v1/messages", ['to' => ['+351917100001', '+351917100002'], 'text' => 'x'], $capAuth);
    [$c2, , $j] = http('POST', "$base/api/v1/messages", ['to' => '+351917100003', 'text' => 'x'], $capAuth);
    [$c3, $b] = http('GET', "$base/cgi-bin/sendsms?username=capco&password=cap-pw&to=%2B351917100003&text=x");
    check($c === 202 && $c2 === 429 && ($j['retry_after'] ?? 0) === 60 && str_contains($j['error'], 'Too many messages waiting')
        && $c3 === 429 && (int) val("SELECT COUNT(*) FROM messages WHERE to_number LIKE '+3519171%'") === 2,
        'over max_queued_per_client waiting messages → 429, nothing queued');
    file_put_contents($cfgFile, $plain);
    q("DELETE FROM messages WHERE to_number LIKE '+3519171%'");
    q("UPDATE clients SET active = 0 WHERE username = 'capco'");
    $t0 = microtime(true);
    $err = http_call('POST', "http://127.0.0.1:$sinkPort/slow", '', [], $ans, microtime(true) + 1);
    check($err !== null && microtime(true) - $t0 < 2, 'a slow callback address is given up at the deadline');
    $err = http_call('GET', "http://127.0.0.1:$sinkPort/big", null, [], $ans);
    check($err === null && strlen($ans) === 65536, 'a large answer is read only up to 64 KB');

    echo "Uncertain results, idempotency\n";
    q('INSERT INTO clients (name, username, password_hash, created_at, resend_uncertain) VALUES (?, ?, ?, ?, 1)',
        ['Resend', 'resendco', password_hash('r-pw', PASSWORD_DEFAULT), time()]);
    $cRe = (int) db()->lastInsertId();
    q('INSERT INTO clients (name, username, password_hash, created_at, resend_uncertain) VALUES (?, ?, ?, ?, 0)',
        ['No dup', 'nodupco', password_hash('n-pw', PASSWORD_DEFAULT), time()]);
    $cNo = (int) db()->lastInsertId();
    $dev = row('SELECT * FROM devices WHERE id = ?', [$pIn]);
    $took = function (int $client, string $to) use ($pIn): string {
        $uid = enqueue($client, $to, 'x', '', 'json', "http://127.0.0.1:" . $GLOBALS['sinkPort'] . '/u', 0);
        q("UPDATE messages SET status = 'leased', device_id = ?, lease_until = ?, taken_at = ?, attempts = 1 WHERE uid = ?",
            [$pIn, time() - 1, time() - 130, $uid]);
        return $uid;
    };
    $st = fn(string $uid) => row('SELECT * FROM messages WHERE uid = ?', [$uid]);
    $u1 = $took($cRe, '+351918000001');
    $u2 = $took($cRe, '+351918000002');
    $u3 = $took($cNo, '+351918000003');
    housekeeping();
    check($st($u1)['status'] === 'uncertain' && (int) $st($u1)['device_id'] === $pIn && (int) $st($u1)['lease_until'] > time(),
        'lease ran out without a report: uncertain, still with its phone, not given to another');
    check(device_report($dev, $u1, 'sent', '') === null && $st($u1)['status'] === 'sent', 'the phone\'s late report settles it');
    q("UPDATE messages SET lease_until = ? WHERE status = 'uncertain'", [time() - 1]);
    housekeeping();
    check($st($u2)['status'] === 'queued' && $st($u2)['device_id'] === null, 'still silent: sent again for a client that resends');
    check($st($u3)['status'] === 'failed' && $st($u3)['error'] === UNCERTAIN_ERROR && val('SELECT COUNT(*) FROM callbacks WHERE message_id = ?', [$st($u3)['id']]),
        'failed (and the client told) for a client that does not resend');
    $u4 = $took($cRe, '+351918000004');
    q('UPDATE messages SET lease_until = ? WHERE uid = ?', [time() + 100, $u4]);
    q('UPDATE devices SET min_interval = 3600, last_lease_at = ? WHERE id = ?', [time(), $pIn]);
    lease_next(row('SELECT * FROM devices WHERE id = ?', [$pIn]));
    check($st($u4)['status'] === 'queued' && (int) $st($u4)['attempts'] === 0,
        'the phone asks for a message while holding one: it never got it, back to the queue');
    $u5 = $took($cRe, '+351918000005');
    q('UPDATE messages SET lease_until = ? WHERE uid = ?', [time() + 100, $u5]);
    check(device_report($dev, $u5, 'uncertain', '') === null && $st($u5)['status'] === 'uncertain'
        && $st($u5)['error'] === APP_STOPPED_ERROR && (int) $st($u5)['lease_until'] > time(),
        'the phone reports it stopped mid-send: uncertain, waiting');
    lease_next(row('SELECT * FROM devices WHERE id = ?', [$pIn]));
    check($st($u5)['status'] === 'uncertain' && (int) $st($u5)['device_id'] === $pIn,
        'asking for a message then does not put it back in the queue');
    q('UPDATE messages SET lease_until = ? WHERE uid = ?', [time() - 1, $u5]);
    housekeeping();
    check($st($u5)['status'] === 'queued' && $st($u5)['error'] === '', 'after the wait, the client\'s choice (sent again)');
    check(device_report($dev, $u5, 'uncertain', '') !== null, 'uncertain on a queued message is refused (the phone drops it)');
    q('UPDATE devices SET min_interval = 0 WHERE id = ?', [$pIn]);
    q("UPDATE messages SET status = 'failed' WHERE client_id IN (?, ?) AND status = 'queued'", [$cRe, $cNo]);
    [$c, $b] = $admin('GET', "$base/admin/clients/nodupco");
    check(str_contains($b, 'name="resend_uncertain"') && str_contains($b, '<option value="0" selected>'), 'the client page has the choice');

    $reAuth = ['Authorization: Basic ' . base64_encode('resendco:r-pw')];
    $req = ['to' => ['+351918100001', '+351918100002'], 'text' => 'once'];
    [$c, , $j] = http('POST', "$base/api/v1/messages", $req, array_merge($reAuth, ['Idempotency-Key: order-42']));
    $n = (int) val("SELECT COUNT(*) FROM messages WHERE to_number LIKE '+3519181%'");
    [$c2, , $j2, $h2] = http('POST', "$base/api/v1/messages", $req, array_merge($reAuth, ['Idempotency-Key: order-42']));
    check($c === 202 && $c2 === 202 && $j2 === $j && stripos($h2, 'Idempotent-Replayed: true') !== false && $n === 2
        && (int) val("SELECT COUNT(*) FROM messages WHERE to_number LIKE '+3519181%'") === 2,
        'the same request with the same Idempotency-Key: the first answer again, nothing queued twice');
    [$c] = http('POST', "$base/api/v1/messages", ['to' => '+351918100003', 'text' => 'other'], array_merge($reAuth, ['Idempotency-Key: order-42']));
    check($c === 409, 'the same key with another request → 409');
    [$c] = http('POST', "$base/api/v1/messages", $req, array_merge($auth, ['Idempotency-Key: order-42']));
    check($c === 202 && (int) val("SELECT COUNT(*) FROM messages WHERE to_number LIKE '+3519181%'") === 4, 'keys are per client');
    [$c] = http('POST', "$base/api/v1/messages", $req, array_merge($reAuth, ['Idempotency-Key: has space']));
    check($c === 400, 'an invalid key → 400');
    q("UPDATE messages SET status = 'failed' WHERE to_number LIKE '+3519181%'");

    echo "Health\n";
    [$c, , $j] = http('GET', "$base/health");
    [, $b] = $admin('GET', "$base/admin");
    check($c === 503 && $j['checks']['cron'] === false && $j['checks']['key'] === true && str_contains($b, 'Needs attention')
        && str_contains($b, 'The cron has never run'), 'cron never run: /health 503, and the dashboard says so');
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/cron.php'), $o, $rc);
    [$c, , $j] = http('GET', "$base/health");
    check($rc === 0 && $j['checks']['cron'] === true && setting('cron_at') !== null, 'the cron leaves its time');
    $fp = setting('text_key_fingerprint');
    $keyFile = "$dir/text.key";
    $goodKey = file_get_contents($keyFile);
    file_put_contents($keyFile, base64_encode(random_bytes(32)) . "\n");
    [$c, , $j] = http('GET', "$base/health");
    [, $b] = $admin('GET', "$base/admin");
    check($c === 503 && $j['checks']['key'] === false && str_contains($b, 'not the one the stored text was written with')
        && setting('text_key_fingerprint') === $fp, 'another encryption key than the text was written with is noticed');
    file_put_contents($keyFile, $goodKey);
    set_setting('text_key_fingerprint', '0000000000000000');
    [$c, , $j] = http('GET', "$base/health");
    check($j['checks']['key'] === true && setting('text_key_fingerprint') === $fp,
        'a fingerprint from before 1.3.0, with the right key, is taken over');
    q("UPDATE messages SET created_at = ? WHERE status = 'queued' AND client_id = 0", [time()]);
    q("UPDATE devices SET last_seen_at = ?, active = 1, paused = 0 WHERE id = ?", [time(), $pIn]);
    q("UPDATE messages SET status = 'failed' WHERE status = 'queued' AND created_at < ?", [time() - 900]);
    [$c, , $j] = http('GET', "$base/health");
    check($c === 200 && $j === ['ok' => true, 'checks' => ['cron' => true, 'phones' => true, 'queue' => true, 'key' => true]],
        'all well → 200, only true/false per check');

    echo "HTTPS required\n";
    $plain = file_get_contents($cfgFile);
    file_put_contents($cfgFile, str_replace("'require_https' => false", "'require_https' => true", $plain));
    [$c, , , $h] = http('GET', "$base/admin?x=1");
    check($c === 301 && str_contains($h, "Location: https://127.0.0.1:$port/admin?x=1"), 'a page over HTTP is redirected to HTTPS');
    [$c, , $j] = http('POST', "$base/api/v1/messages", ['to' => '+351913000000', 'text' => 'x'], $auth);
    check($c === 403 && str_contains($j['error'] ?? '', 'HTTPS required'), 'JSON API over HTTP → 403, not a redirect');
    [$c, $b] = http('GET', "$base/cgi-bin/sendsms?username=myapp&password=secret-1&to=%2B351913000000&text=x");
    check($c === 403 && str_contains($b, 'HTTPS required'), 'Kannel interface over HTTP → 403');
    [$c, , $j] = http('POST', "$base/device/v1/next", [], array_merge($tIn, ['X-Forwarded-Proto: https']));
    check($c === 403, 'phone API over HTTP → 403 (X-Forwarded-Proto is not trusted unless configured)');
    [$c] = http('POST', "$base/admin", null, [], ['username' => 'admin', 'password' => $adminPw]);
    check($c === 403, 'admin sign-in over HTTP → 403');
    file_put_contents($cfgFile, str_replace("'require_https' => false", "'require_https' => true, 'trust_forwarded_proto' => true", $plain));
    [$c] = http('POST', "$base/device/v1/next", [], array_merge($tIn, ['X-Forwarded-Proto: https']));
    check($c === 200, 'behind a trusted proxy that received HTTPS: accepted');
    file_put_contents($cfgFile, $plain);

    for ($i = 0; $i < 5; $i++) {
        $login('wrong');
    }
    [$c, $b] = $login($adminPw);
    check($c === 429 && str_contains($b, 'Too many failed attempts'), '5 wrong admin passwords lock the sign-in');
    $log = (string) @file_get_contents("$dir/server.log");
    check(!preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $log), 'no PHP warnings in the server log');
} finally {
    proc_terminate($srv);
    proc_terminate($sinkSrv);
    if ($fails) {
        echo "\nServer log:\n" . @file_get_contents("$dir/server.log");
    }
    array_map('unlink', glob("$dir/*"));
    rmdir($dir);
}
echo $fails ? "\n$fails FAILED\n" : "\nAll passed\n";
exit($fails ? 1 : 0);
