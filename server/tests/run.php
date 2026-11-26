<?php
// lg-smsbridge — end-to-end test with SQLite and PHP's built-in server.
// Usage: php tests/run.php

declare(strict_types=1);

namespace SmsBridge;

$dir = sys_get_temp_dir() . '/smsbridge-test-' . getmypid();
mkdir($dir);
$cfgFile = "$dir/config.php";
file_put_contents($cfgFile, '<?php return ' . var_export([
    'db' => ['dsn' => "sqlite:$dir/db.sqlite"],
    'admin_password_hash' => password_hash('admin-password-test', PASSWORD_DEFAULT),
    'min_interval_seconds' => 0,
    'daily_cap' => 3,
    'lease_seconds' => 2,
    'max_attempts' => 2,
], true) . ';');
putenv("SMSBRIDGE_CONFIG=$cfgFile");

require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/queue.php';
ensure_schema();

$port = 18000 + getmypid() % 1000;
$sink = "$dir/sink.log";
$public = dirname(__DIR__) . '/public';
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $public, "$public/index.php"],
    [1 => ['file', "$dir/server.log", 'a'], 2 => ['file', "$dir/server.log", 'a']], $pipes);
// Callback sink: records every request it gets.
file_put_contents("$dir/sink.php", '<?php file_put_contents(' . var_export($sink, true)
    . ', $_SERVER["REQUEST_METHOD"] . " " . $_SERVER["REQUEST_URI"] . " " . file_get_contents("php://input") . "\n", FILE_APPEND);');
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
    check($c === 400 && trim($b) === 'Invalid receiver number', 'invalid number → 400');
    $dlr = rawurlencode("http://127.0.0.1:$sinkPort/dlr?type=%d&to=%p&id=%I");
    [$c, $b, , $h] = http('GET', "$base/cgi-bin/sendsms?username=myapp&password=secret-1&to=00351912345678"
        . "&text=" . rawurlencode('Código: 123456') . "&from=MyApp&dlr-mask=27&dlr-url=$dlr");
    check($c === 202 && trim($b) === '0: Accepted for delivery', 'accepted → 202 "0: Accepted for delivery"');
    preg_match('/X-Message-Id: ([0-9a-f]{32})/i', $h, $mm);
    $kid = $mm[1] ?? '';
    check($kid !== '', 'X-Message-Id header');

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

    [$c, , $j] = http('POST', "$base/device/v1/next", ['info' => 'battery 90%'], $tok);
    check($c === 200 && $j['message']['id'] === $kid && $j['message']['text'] === 'Código: 123456'
        && $j['message']['to'] === '+351912345678', 'next → first message (FIFO, UTF-8)');
    [$c, , $j] = http('POST', "$base/device/v1/messages/$kid/status", ['status' => 'sent'], $tok);
    check($c === 200, 'report sent');
    [$c] = http('POST', "$base/device/v1/messages/$kid/status", ['status' => 'sent'], $tok);
    check($c === 200, 'repeated report is harmless');
    check(val('SELECT text FROM messages WHERE uid = ?', [$kid]) === null, 'text erased after sending');
    [$c] = http('POST', "$base/device/v1/messages/$kid/status", ['status' => 'delivered'], $tok);
    check($c === 200 && val('SELECT status FROM messages WHERE uid = ?', [$kid]) === 'delivered', 'report delivered');
    [$c] = http('POST', "$base/device/v1/messages/$kid/status", ['status' => 'failed'], $tok);
    check($c === 409, 'delivered → failed refused (409)');

    [$c, , $j] = http('POST', "$base/device/v1/next", [], $tok);
    check($j['message']['id'] === $jid, 'next → JSON message');
    // Do not report: the lease runs out and the message returns to the queue.
    sleep(3);
    [$c, , $j] = http('POST', "$base/device/v1/next", [], $tok);
    check(($j['message']['id'] ?? '') === $jid && (int) val('SELECT attempts FROM messages WHERE uid = ?', [$jid]) === 2,
        'unreported lease returns to the queue (attempt 2)');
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

    echo "Callbacks\n";
    usleep(500000);
    $log = is_file($sink) ? file_get_contents($sink) : '';
    check(str_contains($log, "GET /dlr?type=8&to=%2B351912345678&id=$kid"), 'Kannel DLR for sent (type 8)');
    check(str_contains($log, "GET /dlr?type=1&to=%2B351912345678&id=$kid"), 'Kannel DLR for delivered (type 1)');
    check(str_contains($log, 'POST /json {"id":"' . $jid . '","to":"+351913000000","status":"failed"'), 'JSON callback for failed');

    echo "Admin\n";
    [$c, $b] = http('GET', "$base/admin");
    check($c === 200 && str_contains($b, 'type="password"'), 'admin asks for a password');
    [$c] = http('POST', "$base/admin", null, [], ['password' => 'wrong']);
    check($c === 200, 'wrong admin password stays on login');

    // Signed-in session (cookie jar) for the history page.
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
    [$c] = $admin('POST', "$base/admin", ['password' => 'admin-password-test']);
    check($c === 302, 'admin login redirects');
    [$c, $b] = $admin('GET', "$base/admin");
    check(str_contains($b, 'Ver histórico'), 'dashboard links to the history');
    [$c, $b] = $admin('GET', "$base/admin?view=history");
    check($c === 200 && str_contains($b, '<h2>Histórico</h2>') && str_contains($b, '5 mensagens'), 'history lists all 5 messages');
    [$c, $b] = $admin('GET', "$base/admin?view=history&status=failed");
    check(str_contains($b, '1 mensagem ') && str_contains($b, 'RESULT_<wbr>ERROR_<wbr>NO_<wbr>SERVICE'), 'history filters by status');
    [$c, $b] = $admin('GET', "$base/admin?view=history&to=913");
    check(str_contains($b, '1 mensagem ') && str_contains($b, '+351913000000'), 'history filters by number');
    [$c, $b] = $admin('GET', "$base/admin?view=history&from=2000-01-01&until=2000-01-02");
    check(str_contains($b, '0 mensagens') && str_contains($b, 'Sem mensagens.'), 'history filters by dates');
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
