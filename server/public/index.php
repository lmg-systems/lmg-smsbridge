<?php
// lmg-smsbridge — front controller. The web server's document root is this folder.

declare(strict_types=1);

namespace SmsBridge;

require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/queue.php';
require dirname(__DIR__) . '/src/inbound.php';
require dirname(__DIR__) . '/src/api.php';
require dirname(__DIR__) . '/src/admin.php';
require dirname(__DIR__) . '/src/inbox.php';
require dirname(__DIR__) . '/src/docs.php';

config();
header('X-Content-Type-Options: nosniff');

$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($base !== '' && str_starts_with($path, $base)) {
    $path = substr($path, strlen($base));
}
$path = '/' . trim($path, '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Plain HTTP: passwords, tokens and message text would travel unencrypted. Pages are sent to HTTPS; requests
// that carry credentials or data are refused rather than redirected, so the client is fixed instead of
// sending them in clear on every call.
if (config()['require_https'] && !is_https()) {
    $api = in_array($path, ['/cgi-bin/sendsms', '/sendsms'], true) || str_starts_with($path, '/api/')
        || str_starts_with($path, '/device/');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!$api && in_array($method, ['GET', 'HEAD'], true) && preg_match('/^[A-Za-z0-9.\[\]:-]+$/', $host)) {
        header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
    $msg = 'HTTPS required: use https:// in the server address (this request was sent unencrypted)';
    str_starts_with($path, '/api/') || str_starts_with($path, '/device/')
        ? json_response(403, ['error' => $msg]) : text_response(403, $msg);
    exit;
}

try {
    ensure_schema();
    // An IP locked out after failed sign-ins is refused before any credential is checked.
    $scope = match (true) {
        $path === '/cgi-bin/sendsms', $path === '/sendsms', str_starts_with($path, '/api/') => 'client',
        $path === '/device/v1/pair' => 'pair',
        str_starts_with($path, '/device/') => 'device',
        default => null,
    };
    if ($scope !== null && ($wait = lockout_remaining($scope)) > 0) {
        $msg = 'Too many failed attempts; try again in ' . (int) ceil($wait / 60) . ' min';
        header("Retry-After: $wait");
        $scope === 'client' && !str_starts_with($path, '/api/')
            ? text_response(429, $msg) : json_response(429, ['error' => $msg, 'retry_after' => $wait]);
        exit;
    }
    if ($path === '/admin' || str_starts_with($path, '/admin/')) {
        admin($base, substr($path, strlen('/admin')));
    } elseif (in_array($path, ['/cgi-bin/sendsms', '/sendsms'], true)) {
        ensure_schema();
        kannel_sendsms();
    } elseif ($path === '/api/v1/messages' && $method === 'POST') {
        ensure_schema();
        api_send();
    } elseif (preg_match('#^/api/v1/messages/([0-9a-f]{32})$#', $path, $m) && $method === 'GET') {
        api_status($m[1]);
    } elseif ($path === '/device/v1/pair' && $method === 'POST') {
        ensure_schema();
        device_pair();
    } elseif ($path === '/device/v1/hello' && $method === 'POST') {
        device_hello();
    } elseif ($path === '/device/v1/next' && $method === 'POST') {
        device_next();
    } elseif ($path === '/device/v1/inbound' && $method === 'POST') {
        device_inbound();
    } elseif ($path === '/api/v1/inbound' && $method === 'GET') {
        api_inbound();
    } elseif ($path === '/api/v1/inbound/ack' && $method === 'POST') {
        api_inbound_ack();
    } elseif (preg_match('#^/device/v1/messages/([0-9a-f]{32})/status$#', $path, $m) && $method === 'POST') {
        device_status($m[1]);
    } elseif ($path === '/health' && in_array($method, ['GET', 'HEAD'], true)) {
        // For an uptime monitor: 200 when all is well, 503 when something needs the administrator.
        // Only which check failed, never details.
        $checks = array_map(fn($p) => $p === null, health_checks());
        $ok = !in_array(false, $checks, true);
        json_response($ok ? 200 : 503, ['ok' => $ok, 'checks' => $checks]);
    } elseif ($path === '/docs') {
        docs_page($base);
    } elseif ($path === '/') {
        home_page($base);
    } else {
        text_response(404, 'Not found');
    }
} catch (\Throwable $e) {
    error_log('lmg-smsbridge: ' . $e);
    if (!headers_sent()) {
        text_response(500, 'Internal error');
    }
}

// Status callbacks and incoming SMS are delivered after the answer has gone out, so the phone is not kept
// waiting, and within a few seconds; the rest is left to the next request or the cron.
$answered = false;
if (function_exists('fastcgi_finish_request')) {
    $answered = fastcgi_finish_request();
} elseif (function_exists('litespeed_finish_request')) {
    $answered = litespeed_finish_request();
}
try {
    if (str_starts_with($path, '/device/v1/') || str_starts_with($path, '/admin')) {
        // Where the answer cannot be sent first, the caller waits: then only about 2 seconds.
        $deadline = microtime(true) + ($answered ? 10 : 2);
        run_callbacks(10, $deadline);
        run_inbound(10, $deadline);
    }
} catch (\Throwable $e) {
    error_log('lmg-smsbridge callbacks: ' . $e);
}
