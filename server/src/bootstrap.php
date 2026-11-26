<?php
// lg-smsbridge — configuration, database and small helpers.

declare(strict_types=1);

namespace SmsBridge;

const VERSION = '0.1.0';

function defaults(): array
{
    return [
        'db' => ['dsn' => '', 'user' => null, 'password' => null],
        'admin_password_hash' => '',   // php bin/hash-password.php
        'timezone' => 'Europe/Lisbon',
        'lease_seconds' => 120,        // time a phone has to report a message it took
        'max_attempts' => 3,           // leases before a message fails
        'poll_seconds' => 5,           // idle polling interval suggested to the phone
        'min_interval_seconds' => 10,  // minimum time between two messages of one phone
        'daily_cap' => 200,            // messages per phone in any 24 hours
        'message_ttl_seconds' => 3600, // queued longer than this → expired
        'max_text_length' => 1000,
        'keep_text' => false,          // keep the text after the final state
        'retention_days' => 30,        // then the message row is deleted
        'callback_timeout' => 5,
    ];
}

function config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $path = getenv('SMSBRIDGE_CONFIG') ?: dirname(__DIR__) . '/config.php';
        if (!is_file($path)) {
            http_response_code(500);
            exit("lg-smsbridge: configuration file not found\n");
        }
        $cfg = array_replace_recursive(defaults(), require $path);
        date_default_timezone_set($cfg['timezone']);
    }
    return $cfg;
}

function db(): \PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config()['db'];
        $pdo = new \PDO($c['dsn'], $c['user'], $c['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        if (driver() === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
        }
    }
    return $pdo;
}

function driver(): string
{
    return str_starts_with(config()['db']['dsn'], 'sqlite:') ? 'sqlite' : 'mysql';
}

function q(string $sql, array $params = []): \PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function row(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function val(string $sql, array $params = []): mixed
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

/** Creates the tables on first use (cPanel hosts often have no shell). */
function ensure_schema(): void
{
    try {
        val('SELECT version FROM schema_version');
        return;
    } catch (\PDOException) {
    }
    $sql = file_get_contents(dirname(__DIR__) . '/sql/schema.' . driver() . '.sql');
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        db()->exec($stmt);
    }
    q('INSERT INTO schema_version (version) VALUES (1)');
}

function random_id(): string
{
    return bin2hex(random_bytes(16));
}

function token_hash(string $token): string
{
    return hash('sha256', $token);
}

/** Pairing code: 8 characters without look-alikes, shown as XXXX-XXXX. */
function new_pairing_code(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 8; $i++) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    $now = time();
    q('DELETE FROM pairing_codes WHERE expires_at < ?', [$now]);
    q('INSERT INTO pairing_codes (code_hash, expires_at, created_at) VALUES (?, ?, ?)',
        [token_hash($code), $now + 900, $now]);
    return substr($code, 0, 4) . '-' . substr($code, 4);
}

function normalize_code(string $code): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
}

/** International number: digits with a leading "+"; "00" prefix accepted. */
function normalize_number(string $n): ?string
{
    $n = preg_replace('/[\s().-]/', '', $n);
    if (str_starts_with($n, '00')) {
        $n = '+' . substr($n, 2);
    }
    if (!str_starts_with($n, '+')) {
        $n = '+' . $n;
    }
    return preg_match('/^\+[1-9][0-9]{6,14}$/', $n) ? $n : null;
}

/** Number of SMS parts the text needs (GSM 7-bit or UCS-2). */
function sms_parts(string $text): int
{
    $gsm = '@£$¥èéùìòÇ' . "\n" . 'Øø' . "\r" . 'ÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?'
        . '¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
    $ext = '^{}\\[~]|€';
    $units = 0;
    $isGsm = true;
    foreach (mb_str_split($text) as $ch) {
        if (mb_strpos($gsm, $ch) !== false) {
            $units++;
        } elseif (mb_strpos($ext, $ch) !== false) {
            $units += 2;
        } else {
            $isGsm = false;
            break;
        }
    }
    if (!$isGsm) {
        $units = mb_strlen($text);
        return $units <= 70 ? 1 : (int) ceil($units / 67);
    }
    return $units <= 160 ? 1 : (int) ceil($units / 153);
}

function iso(?int $t): ?string
{
    return $t === null ? null : date('c', $t);
}
