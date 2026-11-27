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
        // Defaults for new phones and clients; each one is then edited in the admin page.
        'min_interval_seconds' => 10,  // new phones: minimum time between two messages
        'daily_cap' => 200,            // new phones: messages in any 24 hours
        'message_ttl_seconds' => 3600, // new clients: queued longer than this → expired (0 = never)
        'max_text_length' => 1000,
        'keep_text' => false,          // keep the text after the final state
        'retention_days' => 30,        // then the message row is deleted
        'callback_timeout' => 5,
        // Failed sign-ins: this many failures from one IP within lockout_window seconds
        // lock that IP out of that kind of access for lockout_seconds (0 failures = off).
        'lockout_failures' => 5,
        'lockout_window' => 900,
        'lockout_seconds' => 900,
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

/** Creates the tables on first use and applies migrations (cPanel hosts often have no shell). */
function ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    try {
        $version = (int) val('SELECT version FROM schema_version');
    } catch (\PDOException) {
        $sql = file_get_contents(dirname(__DIR__) . '/sql/schema.' . driver() . '.sql');
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            db()->exec($stmt);
        }
        q('INSERT INTO schema_version (version) VALUES (1)');
        $version = 1;
    }
    $steps = migrations();
    ksort($steps);
    foreach ($steps as $to => $statements) {
        if ($version < $to) {
            foreach ($statements as $stmt) {
                db()->exec($stmt);
            }
            q('UPDATE schema_version SET version = ?', [$to]);
            $version = $to;
        }
    }
    foreach (q("SELECT * FROM devices WHERE slug = ''")->fetchAll() as $d) {
        update_device_slug($d);
    }
    $done = true;
}

/** URL-friendly form of a name: "Poco F3 Gateway" → "poco-f3-gateway". */
function slugify(string $s, string $fallback): string
{
    $ascii = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) : $s;
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
    return substr($slug, 0, 60) ?: $fallback;
}

/** Gives a phone a unique slug from the name shown for it (alias, else its own name). Returns the slug. */
function update_device_slug(array $d): string
{
    $base = slugify($d['alias'] !== '' ? $d['alias'] : $d['name'], 'phone');
    $slug = $base;
    for ($n = 2; val('SELECT COUNT(*) FROM devices WHERE slug = ? AND id <> ?', [$slug, $d['id']]); $n++) {
        $slug = "$base-$n";
    }
    if ($slug !== $d['slug']) {
        q('UPDATE devices SET slug = ? WHERE id = ?', [$slug, $d['id']]);
    }
    return $slug;
}

/** Schema changes after version 1, written to run on both MariaDB/MySQL and SQLite. */
function migrations(): array
{
    $cfg = config();
    $limits = fn(string $t) => [
        "ALTER TABLE $t ADD COLUMN limit_hour INT NOT NULL DEFAULT 0",
        "ALTER TABLE $t ADD COLUMN limit_day INT NOT NULL DEFAULT 0",
        "ALTER TABLE $t ADD COLUMN limit_week INT NOT NULL DEFAULT 0",
        "ALTER TABLE $t ADD COLUMN limit_month INT NOT NULL DEFAULT 0",
        "ALTER TABLE $t ADD COLUMN min_interval INT NOT NULL DEFAULT 0",
        "ALTER TABLE $t ADD COLUMN window_start VARCHAR(5) NOT NULL DEFAULT ''",
        "ALTER TABLE $t ADD COLUMN window_end VARCHAR(5) NOT NULL DEFAULT ''",
    ];
    return [
        4 => [
            'CREATE TABLE auth_failures (scope VARCHAR(16) NOT NULL, ip VARCHAR(45) NOT NULL, at INT NOT NULL)',
            'CREATE INDEX idx_auth_failures ON auth_failures (scope, ip, at)',
        ],
        3 => [
            "ALTER TABLE devices ADD COLUMN slug VARCHAR(100) NOT NULL DEFAULT ''",
            'CREATE INDEX idx_device_slug ON devices (slug)',
        ],
        2 => array_merge(
            $limits('clients'),
            $limits('devices'),
            [
                'ALTER TABLE clients ADD COLUMN ttl_seconds INT NOT NULL DEFAULT ' . (int) $cfg['message_ttl_seconds'],
                'ALTER TABLE clients ADD COLUMN last_taken_at INT NULL',
                "ALTER TABLE devices ADD COLUMN device_key VARCHAR(64) NOT NULL DEFAULT ''",
                "ALTER TABLE devices ADD COLUMN alias VARCHAR(100) NOT NULL DEFAULT ''",
                'ALTER TABLE messages ADD COLUMN taken_at INT NULL',
                'CREATE INDEX idx_device_key ON devices (device_key)',
                'CREATE INDEX idx_client_taken ON messages (client_id, taken_at)',
                // Phones paired before limits existed keep the old global limits.
                'UPDATE devices SET limit_day = ' . (int) $cfg['daily_cap'] . ', min_interval = '
                    . (int) $cfg['min_interval_seconds'],
            ]
        ),
    ];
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

// --- Lockout after failed sign-ins ------------------------------------------------------------

/** Kinds of access that are locked separately. */
const LOCKOUT_SCOPES = ['admin' => 'Admin sign-in', 'client' => 'Client API', 'pair' => 'Phone pairing',
    'device' => 'Phone token'];

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/** Seconds that $ip is still locked out of $scope (0 = not locked). */
function lockout_remaining(string $scope, ?string $ip = null): int
{
    $cfg = config();
    $max = (int) $cfg['lockout_failures'];
    if ($max <= 0) {
        return 0;
    }
    $ip ??= client_ip();
    $now = time();
    $latest = val('SELECT MAX(at) FROM auth_failures WHERE scope = ? AND ip = ?', [$scope, $ip]);
    if ($latest === null || (int) $latest <= $now - (int) $cfg['lockout_seconds']) {
        return 0;
    }
    // Locked when the latest failure completed $max failures within the window.
    $n = (int) val('SELECT COUNT(*) FROM auth_failures WHERE scope = ? AND ip = ? AND at > ?',
        [$scope, $ip, (int) $latest - (int) $cfg['lockout_window']]);
    return $n >= $max ? (int) $latest + (int) $cfg['lockout_seconds'] - $now : 0;
}

function record_failure(string $scope): void
{
    q('INSERT INTO auth_failures (scope, ip, at) VALUES (?, ?, ?)', [$scope, client_ip(), time()]);
}

function clear_failures(string $scope, ?string $ip = null): void
{
    q('DELETE FROM auth_failures WHERE scope = ? AND ip = ?', [$scope, $ip ?? client_ip()]);
}

/** IPs locked right now: [[scope, ip, failures, seconds left], …]. */
function active_lockouts(): array
{
    $cfg = config();
    $out = [];
    foreach (q('SELECT scope, ip, COUNT(*) AS n FROM auth_failures WHERE at > ? GROUP BY scope, ip ORDER BY scope, ip',
        [time() - (int) $cfg['lockout_window'] - (int) $cfg['lockout_seconds']])->fetchAll() as $r) {
        $left = lockout_remaining($r['scope'], $r['ip']);
        if ($left > 0) {
            $out[] = [$r['scope'], $r['ip'], (int) $r['n'], $left];
        }
    }
    return $out;
}
