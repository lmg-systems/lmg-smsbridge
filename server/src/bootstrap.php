<?php
// lmg-smsbridge — configuration, database and small helpers.

declare(strict_types=1);

namespace SmsBridge;

const VERSION = '1.3.0';

function defaults(): array
{
    return [
        'db' => ['dsn' => '', 'user' => null, 'password' => null],
        'timezone' => 'Europe/Lisbon',
        'lease_seconds' => 120,        // time a phone has to report a message it took
        // Then the message is "uncertain" (the phone may have sent it) for this long, waiting for that phone's
        // report; after it, the client's choice: send it again (a duplicate is possible) or fail it.
        'uncertain_seconds' => 600,
        'max_attempts' => 3,           // leases before a message fails
        'poll_seconds' => 5,           // idle polling interval suggested to the phone
        // Defaults for new phones and clients; each one is then edited in the admin page.
        'min_interval_seconds' => 10,  // new phones: minimum time between two messages
        'daily_cap' => 200,            // new phones: messages in any 24 hours
        'message_ttl_seconds' => 3600, // new clients: queued longer than this → expired (0 = never)
        'max_text_length' => 1000,
        'max_recipients' => 100,       // numbers in one request (Kannel or JSON)
        'max_queued_per_client' => 1000, // messages a client may have waiting; more are refused with 429 (0 = no limit)
        // Country code for numbers sent without + or 00 (e.g. '351'); '' = such numbers are international.
        'default_country_code' => '',
        // Message text (sent and received) is stored encrypted and kept for each client's chosen number of
        // days (text_days on the client, set on its own page: 0 = erased once final, -1 = kept for ever).
        // This value is the one new clients start with, and the one for messages sent from the admin page.
        'text_days' => 90,
        'keep_text' => false,          // true = keep the text until the row is deleted, whatever the client chose
        // Encryption key for the text: base64 of 32 bytes here, or else a key file the server creates
        // (default: var/text.key beside the database folder, chmod 600). Never in the database.
        'text_key' => '',
        'text_key_file' => '',
        'retention_days' => 90,        // then the message row is deleted (never before its text)
        // Warnings on the dashboard and at /health: the cron silent this long, a message queued this long.
        'alert_cron_minutes' => 5,
        'alert_queue_minutes' => 15,
        'callback_timeout' => 5,
        // Failed sign-ins: this many failures from one IP within lockout_window seconds
        // lock that IP out of that kind of access for lockout_seconds (0 failures = off).
        'lockout_failures' => 5,
        'lockout_window' => 900,
        'lockout_seconds' => 900,
        // Incoming SMS (docs/inbound-sms.md).
        'inbound_link_days' => 7,        // a reply links to a message sent to that number within this many days
        'inbound_unassigned_days' => 7,  // unassigned messages are deleted after this many days
        'inbound_per_minute' => 120,     // incoming messages accepted per phone per minute
        'optout_keywords' => ['STOP', 'PARAR', 'SAIR', 'CANCELAR', 'UNSUBSCRIBE'],
        'optin_keywords' => ['START', 'INICIAR'],
        // Callbacks and webhooks to private or reserved addresses (127.0.0.1, 10.x, 192.168.x…) are refused unless true.
        'allow_private_callbacks' => false,
        // Plain HTTP: the client API, the phone API and sign-ins are refused, pages are redirected to HTTPS.
        // false only for tests on a local network.
        'require_https' => true,
        // Behind a proxy that ends HTTPS and forwards plain HTTP (e.g. Cloudflare): trust its X-Forwarded-Proto.
        'trust_forwarded_proto' => false,
        // Installation code asked for before the admin password is set (default: var/setup.code, created by the server).
        'setup_code_file' => '',
    ];
}

function config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $path = getenv('SMSBRIDGE_CONFIG') ?: dirname(__DIR__) . '/config.php';
        if (!is_file($path)) {
            http_response_code(500);
            exit("lmg-smsbridge: configuration file not found\n");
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
    if (class_exists('Normalizer')) {
        // Accents off first ("Évora" → "Evora"), the same on every system.
        $s = preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($s, \Normalizer::FORM_D));
    }
    $ascii = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) : $s;
    // Some iconv versions write accents as marks beside the letter ("C^amara"): drop them.
    $ascii = preg_replace('/[\^~\'`"]/', '', $ascii);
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
    $auto = driver() === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    return [
        14 => [
            // The ESP32 board's address on its Wi-Fi network, shown beside its Wi-Fi signal.
            "ALTER TABLE devices ADD COLUMN wifi_ip VARCHAR(45) NOT NULL DEFAULT ''",
        ],
        13 => [
            // Signal values in dBm, when the device sends them (the ESP32 board): mobile RSSI and Wi-Fi RSSI.
            'ALTER TABLE devices ADD COLUMN rssi_dbm INT NULL',
            'ALTER TABLE devices ADD COLUMN wifi_dbm INT NULL',
        ],
        12 => [
            // Last time the client sent its password in the URL (Kannel GET), shown as a warning on its page.
            'ALTER TABLE clients ADD COLUMN kannel_get_at INT NULL',
            // A message whose phone went silent after taking it: 1 = send it again after uncertain_seconds, 0 = fail it.
            'ALTER TABLE clients ADD COLUMN resend_uncertain INT NOT NULL DEFAULT 1',
            // JSON API requests with an Idempotency-Key: the same key returns the same answer for 24 hours.
            'CREATE TABLE idempotency (client_id INT NOT NULL, idem_key VARCHAR(64) NOT NULL, request_hash CHAR(64) NOT NULL,
                response TEXT NULL, created_at INT NOT NULL, PRIMARY KEY (client_id, idem_key))',
        ],
        11 => [
            // Days the text of this client's messages (sent and received) is kept, chosen on its own page.
            'ALTER TABLE clients ADD COLUMN text_days INT NOT NULL DEFAULT ' . (int) $cfg['text_days'],
        ],
        10 => [
            // Incoming SMS: replies linked to a client, unassigned messages, opt-out/opt-in and the SIM's own messages.
            "CREATE TABLE inbound_messages (id $auto, uid VARCHAR(64) NOT NULL UNIQUE, device_id INT NULL,
                sim INT NOT NULL DEFAULT 0, sender VARCHAR(64) NOT NULL, sender_raw VARCHAR(64) NOT NULL DEFAULT '',
                text TEXT NULL, parts INT NOT NULL DEFAULT 1, received_at INT NOT NULL, created_at INT NOT NULL,
                kind VARCHAR(12) NOT NULL, client_id INT NULL, in_reply_to CHAR(32) NULL,
                delivery_status VARCHAR(12) NOT NULL DEFAULT 'none', attempts INT NOT NULL DEFAULT 0,
                next_attempt_at INT NULL, last_error VARCHAR(255) NOT NULL DEFAULT '', finished_at INT NULL)",
            'CREATE INDEX idx_in_client ON inbound_messages (client_id, id)',
            'CREATE INDEX idx_in_kind ON inbound_messages (kind, id)',
            'CREATE INDEX idx_in_sender ON inbound_messages (sender)',
            'CREATE INDEX idx_in_delivery ON inbound_messages (delivery_status, next_attempt_at)',
            'CREATE INDEX idx_in_device ON inbound_messages (device_id, created_at)',
            'CREATE INDEX idx_to_number ON messages (to_number, device_id)',
            "CREATE TABLE opt_outs (client_id INT NOT NULL, number VARCHAR(20) NOT NULL, created_at INT NOT NULL,
                source VARCHAR(8) NOT NULL DEFAULT 'keyword', PRIMARY KEY (client_id, number))",
            // How each client gets its incoming messages.
            "ALTER TABLE clients ADD COLUMN in_webhook_url VARCHAR(1000) NOT NULL DEFAULT ''",
            "ALTER TABLE clients ADD COLUMN in_webhook_secret VARCHAR(64) NOT NULL DEFAULT ''",
            "ALTER TABLE clients ADD COLUMN in_kannel_url VARCHAR(1000) NOT NULL DEFAULT ''",
            'ALTER TABLE clients ADD COLUMN in_pull INT NOT NULL DEFAULT 0',
            "ALTER TABLE clients ADD COLUMN auto_reply VARCHAR(500) NOT NULL DEFAULT ''",
            // Forwarding of incoming SMS, switched per phone on the server.
            'ALTER TABLE devices ADD COLUMN inbound INT NOT NULL DEFAULT 1',
        ],
        9 => [
            // Paused in the app: the phone keeps in touch but takes no messages.
            'ALTER TABLE devices ADD COLUMN paused INT NOT NULL DEFAULT 0',
        ],
        8 => [
            // The mobile network the phone reports with each request: operator, type (LTE, 5G…), signal 0–4.
            "ALTER TABLE devices ADD COLUMN operator VARCHAR(64) NOT NULL DEFAULT ''",
            "ALTER TABLE devices ADD COLUMN net_type VARCHAR(16) NOT NULL DEFAULT ''",
            'ALTER TABLE devices ADD COLUMN signal_level INT NULL',
        ],
        7 => [
            // Messages sent from the admin page: origin 'admin'; without a client (client_id 0) when sent from the
            // dashboard or a phone's page. A message pinned to a phone is only sent through that phone.
            "ALTER TABLE messages ADD COLUMN origin VARCHAR(8) NOT NULL DEFAULT ''",
            'ALTER TABLE messages ADD COLUMN pin_device_id INT NULL',
            // Earlier dashboard tests were stored under the first client, with sender 'admin'.
            "UPDATE messages SET origin = 'admin', client_id = 0 WHERE sender = 'admin' AND callback_kind = '' AND callback_url = ''",
        ],
        6 => [
            // Which phones send which clients' messages; each side may restrict itself to its links.
            'CREATE TABLE client_devices (client_id INT NOT NULL, device_id INT NOT NULL, PRIMARY KEY (client_id, device_id))',
            'ALTER TABLE clients ADD COLUMN phones_restricted INT NOT NULL DEFAULT 0',
            'ALTER TABLE devices ADD COLUMN clients_restricted INT NOT NULL DEFAULT 0',
            // Distribution between phones: role (1 main, 2 backup), backup delay and weight.
            'ALTER TABLE devices ADD COLUMN priority INT NOT NULL DEFAULT 1',
            'ALTER TABLE devices ADD COLUMN backup_delay INT NOT NULL DEFAULT 60',
            'ALTER TABLE devices ADD COLUMN weight INT NOT NULL DEFAULT 1',
        ],
        5 => [
            'CREATE TABLE settings (name VARCHAR(64) NOT NULL PRIMARY KEY, value TEXT NOT NULL)',
        ],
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

// --- Message text, encrypted at rest ----------------------------------------------------------

/** The 32-byte key: from the configuration, else from the key file, created the first time. */
function text_key(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    $cfg = config();
    if ($cfg['text_key'] !== '') {
        $key = (string) base64_decode((string) $cfg['text_key'], true);
        if (strlen($key) !== 32) {
            throw new \RuntimeException('text_key must be base64 of 32 bytes');
        }
        return $key;
    }
    $file = $cfg['text_key_file'] !== '' ? (string) $cfg['text_key_file'] : dirname(__DIR__) . '/var/text.key';
    if (!is_file($file)) {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        // 'x': only one request creates it; another one that loses the race reads the winner's key.
        if ($h = @fopen($file, 'x')) {
            fwrite($h, base64_encode(random_bytes(32)) . "\n");
            fclose($h);
            chmod($file, 0600);
        }
    }
    $key = (string) base64_decode(trim((string) file_get_contents($file)), true);
    if (strlen($key) !== 32) {
        throw new \RuntimeException('invalid key file ' . basename($file));
    }
    return $key;
}

/**
 * The key is the one the stored text was written with: a fingerprint of it is kept in the settings the first
 * time. Null when it matches; else what is wrong (a database restored without its key file, or with another).
 * A fingerprint that does not match is taken over when the key opens the newest stored text, or no text is
 * kept: that is a fingerprint from before 1.3.0 (another check text), and nothing stored is lost.
 */
function key_problem(): ?string
{
    try {
        $fp = substr(hash_hmac('sha256', 'lmg-smsbridge key check', text_key()), 0, 16);
    } catch (\Throwable $e) {
        return 'The encryption key cannot be read: ' . $e->getMessage();
    }
    $known = setting('text_key_fingerprint');
    if ($known === null || (!hash_equals($known, $fp) && key_fits_stored_text())) {
        set_setting('text_key_fingerprint', $fp);
        return null;
    }
    return hash_equals($known, $fp) ? null
        : 'The encryption key is not the one the stored text was written with: the text cannot be read. '
          . 'Restore the key file (var/text.key) from the same backup as the database.';
}

/** Whether the key opens the newest encrypted text kept (sent or received); true when none is kept. */
function key_fits_stored_text(): bool
{
    $newest = null;
    foreach (['messages', 'inbound_messages'] as $table) {
        $row = row("SELECT text, created_at FROM $table WHERE text LIKE 'enc%' ORDER BY created_at DESC, id DESC LIMIT 1");
        if ($row && preg_match('/^enc[12]:/', (string) $row['text']) && ($newest === null || $row['created_at'] > $newest['created_at'])) {
            $newest = $row;
        }
    }
    return $newest === null || unseal((string) $newest['text']) !== null;
}

/**
 * Encrypts a text for the database: "enc1:" + base64(nonce, libsodium secretbox), or "enc2:" +
 * base64(iv, tag, AES-256-GCM) on a PHP without libsodium. Both read back on any server that has the key.
 */
function seal(?string $text, ?bool $sodium = null): ?string
{
    if ($text === null) {
        return null;
    }
    if ($sodium ?? function_exists('sodium_crypto_secretbox')) {
        $nonce = random_bytes(24);
        return 'enc1:' . base64_encode($nonce . sodium_crypto_secretbox($text, $nonce, text_key()));
    }
    $iv = random_bytes(12);
    $cipher = openssl_encrypt($text, 'aes-256-gcm', text_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return 'enc2:' . base64_encode($iv . $tag . $cipher);
}

/** The plain text of a stored one (older rows may be plain). Null when erased or unreadable. */
function unseal(?string $stored): ?string
{
    if ($stored === null || !preg_match('/^enc[12]:/', $stored)) {
        return $stored;
    }
    $raw = base64_decode(substr($stored, 5), true);
    if ($raw === false) {
        return null;
    }
    if ($stored[3] === '1') {
        if (strlen($raw) <= 24 || !function_exists('sodium_crypto_secretbox_open')) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), text_key());
    } else {
        if (strlen($raw) < 28) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', text_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    }
    return $plain === false ? null : $plain;
}

/**
 * Days the text of a client's messages is kept: 0 = erased once final, -1 = for ever
 * (client 0 = sent from the admin page: the server's default).
 */
function text_days(int $clientId): int
{
    $d = $clientId > 0 ? val('SELECT text_days FROM clients WHERE id = ?', [$clientId]) : null;
    return max(-1, (int) ($d ?? config()['text_days']));
}

/** A posted number of days: empty = for ever (-1), else 0 to 36500. */
function posted_text_days(mixed $raw): int
{
    $raw = trim((string) $raw);
    return $raw === '' ? -1 : max(0, min(36500, (int) $raw));
}

/** "for ever", "erased once final", "90 days". */
function text_days_label(int $days): string
{
    return $days < 0 ? 'kept for ever' : ($days === 0 ? 'erased once final' : "kept $days day" . ($days === 1 ? '' : 's'));
}

/** Seconds before which a client's message rows may be deleted, or null when they are kept for ever. */
function row_cutoff(int $clientId, int $now): ?int
{
    $days = text_days($clientId);
    return $days < 0 ? null : $now - max((int) config()['retention_days'], $days) * 86400;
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
/**
 * Digits after the country code, [min, max, country], for the countries checked strictly.
 * Country codes are prefix-free, so the first match by length 1–3 is the right one.
 * Other countries only get the general E.164 check (7 to 15 digits in all).
 */
const NATIONAL_LENGTHS = [
    '1' => [10, 10, 'USA/Canada'], '7' => [10, 10, 'Russia/Kazakhstan'], '20' => [8, 10, 'Egypt'],
    '27' => [9, 9, 'South Africa'], '30' => [10, 10, 'Greece'], '31' => [9, 9, 'Netherlands'],
    '32' => [8, 9, 'Belgium'], '33' => [9, 9, 'France'], '34' => [9, 9, 'Spain'], '36' => [8, 9, 'Hungary'],
    '39' => [6, 11, 'Italy'], '40' => [9, 9, 'Romania'], '41' => [9, 9, 'Switzerland'],
    '44' => [9, 10, 'United Kingdom'], '45' => [8, 8, 'Denmark'], '47' => [8, 8, 'Norway'],
    '48' => [9, 9, 'Poland'], '49' => [6, 13, 'Germany'], '52' => [10, 10, 'Mexico'],
    '54' => [10, 11, 'Argentina'], '55' => [10, 11, 'Brazil'], '61' => [9, 9, 'Australia'],
    '81' => [9, 10, 'Japan'], '91' => [10, 10, 'India'], '93' => [9, 9, 'Afghanistan'],
    '238' => [7, 7, 'Cape Verde'], '239' => [7, 7, 'São Tomé and Príncipe'], '244' => [9, 9, 'Angola'],
    '245' => [7, 9, 'Guinea-Bissau'], '258' => [8, 9, 'Mozambique'], '351' => [9, 9, 'Portugal'],
    '353' => [7, 9, 'Ireland'], '670' => [7, 8, 'Timor-Leste'], '853' => [8, 8, 'Macau'],
];

/**
 * Normalizes a receiver to international format (+ and digits). Returns [number, null], or
 * [null, reason] when the number cannot be right. A number without + or 00 gets the configured
 * default_country_code, unless it already starts with it; with no default it is read as
 * international (Kannel clients often send 351912345678).
 */
function check_number(string $raw): array
{
    $n = preg_replace('/[\s().\/-]/', '', trim($raw));
    if (str_starts_with($n, '00')) {
        $n = '+' . substr($n, 2);
    } elseif (!str_starts_with($n, '+')) {
        $cc = preg_replace('/\D/', '', (string) config()['default_country_code']);
        $n = '+' . ($cc !== '' && !str_starts_with($n, $cc) ? $cc : '') . ltrim($n, '0');
    }
    if (!preg_match('/^\+[1-9][0-9]{6,14}$/', $n)) {
        return [null, 'Invalid receiver number' . ($raw !== '' ? ' ' . $raw : '')
            . ': use the international format, e.g. +351912345678'];
    }
    for ($len = 1; $len <= 3; $len++) {
        $cc = substr($n, 1, $len);
        if (isset(NATIONAL_LENGTHS[$cc])) {
            [$min, $max, $country] = NATIONAL_LENGTHS[$cc];
            $digits = strlen($n) - 1 - $len;
            if ($digits < $min || $digits > $max) {
                return [null, "Invalid receiver number $n: numbers in $country (+$cc) have "
                    . ($min === $max ? $min : "$min to $max") . ' digits after the country code, this one has '
                    . $digits . '. Is the country code missing (e.g. +351912345678)?'];
            }
            break;
        }
    }
    return [$n, null];
}

function normalize_number(string $n): ?string
{
    return check_number($n)[0];
}

/**
 * Plain-language explanation of an error a phone reported (Android's SmsManager RESULT_*
 * names, as the app sends them), or null when there is none.
 */
function error_hint(string $error): ?string
{
    $hints = [
        'The phone\'s modem refused the message. Most often the number is wrong or incomplete (check the country code).'
            => ['RIL_MODEM_ERR', 'RIL_INVALID_ARGUMENTS', 'INVALID_SMS_FORMAT', 'RIL_ENCODING_ERR', 'INVALID_SMSC_ADDRESS', 'RIL_INVALID_SMSC_ADDRESS'],
        'The phone has no mobile network: no signal, airplane mode or no SIM card.'
            => ['NO_SERVICE', 'RADIO_OFF', 'RADIO_NOT_AVAILABLE', 'NETWORK_NOT_READY', 'RIL_SIM_ABSENT'],
        'The operator rejected the message: check that the SIM has credit and may send SMS.'
            => ['NETWORK_REJECT', 'OPERATION_NOT_ALLOWED', 'RIL_SMS_SEND_FAIL_RETRY', 'REQUEST_NOT_SUPPORTED'],
        'Android needs a default SMS app on the phone (e.g. Messages): choose one in the phone\'s settings.'
            => ['NO_DEFAULT_SMS_APP'],
        'Android\'s own limit on SMS sent by an app was reached; it resets after a while.'
            => ['LIMIT_EXCEEDED'],
        'Android blocked a message to a short (premium) number.'
            => ['SHORT_CODE_NOT_ALLOWED', 'SHORT_CODE_NEVER_ALLOWED'],
        'The SIM only allows numbers on its fixed dialling list (FDN).'
            => ['FDN_CHECK_FAILURE'],
        'The phone\'s radio did not answer in time.'
            => ['no answer from the radio'],
    ];
    foreach ($hints as $hint => $keys) {
        foreach ($keys as $k) {
            if ($error !== '' && str_contains($error, $k)) {
                return $hint;
            }
        }
    }
    return null;
}

// GSM 03.38 alphabet: basic characters cost one unit, extension characters two.
const GSM_BASIC = '@£$¥èéùìòÇ' . "\n" . 'Øø' . "\r" . 'ÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?'
    . '¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
const GSM_EXT = '^{}\\[~]|€' . "\f";

/**
 * Splits a text as SMS does: GSM 7-bit (160 units, or 153 per part) when every character is in
 * the GSM alphabet, else Unicode (70 UTF-16 units, or 67 per part). A character is never cut
 * between parts. The admin page runs the same algorithm in JavaScript (sms_split_js()).
 * Returns ['encoding' => 'GSM'|'Unicode', 'units' => int, 'segments' => string[]].
 */
function sms_split(string $text): array
{
    $chars = mb_str_split($text);
    $gsm = true;
    foreach ($chars as $ch) {
        if (mb_strpos(GSM_BASIC, $ch) === false && mb_strpos(GSM_EXT, $ch) === false) {
            $gsm = false;
            break;
        }
    }
    $cost = $gsm
        ? fn(string $ch) => mb_strpos(GSM_EXT, $ch) !== false ? 2 : 1
        : fn(string $ch) => mb_ord($ch) > 0xFFFF ? 2 : 1;
    [$single, $per] = $gsm ? [160, 153] : [70, 67];
    $units = 0;
    foreach ($chars as $ch) {
        $units += $cost($ch);
    }
    $segments = [];
    if ($units <= $single) {
        $segments = $text === '' ? [] : [$text];
    } else {
        $cur = '';
        $used = 0;
        foreach ($chars as $ch) {
            $c = $cost($ch);
            if ($used + $c > $per) {
                $segments[] = $cur;
                $cur = '';
                $used = 0;
            }
            $cur .= $ch;
            $used += $c;
        }
        $segments[] = $cur;
    }
    return ['encoding' => $gsm ? 'GSM' : 'Unicode', 'units' => $units, 'segments' => $segments];
}

/** Number of SMS parts the text needs. */
function sms_parts(string $text): int
{
    return max(1, count(sms_split($text)['segments']));
}

function iso(?int $t): ?string
{
    return $t === null ? null : date('c', $t);
}

// --- Lockout after failed sign-ins ------------------------------------------------------------

/** Kinds of access that are locked separately. */
const LOCKOUT_SCOPES = ['admin' => 'Sign-in page', 'client' => 'Client API', 'pair' => 'Phone pairing',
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

// --- Settings kept in the database ------------------------------------------------------------

function setting(string $name): ?string
{
    $v = val('SELECT value FROM settings WHERE name = ?', [$name]);
    return $v === null ? null : (string) $v;
}

function set_setting(string $name, string $value): void
{
    db()->beginTransaction();
    q('DELETE FROM settings WHERE name = ?', [$name]);
    q('INSERT INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
    db()->commit();
}

/** Whether this request came over HTTPS (or through a trusted proxy that received it over HTTPS). */
function is_https(): bool
{
    $on = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    if (($on !== '' && $on !== 'off') || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https') {
        return true;
    }
    $forwarded = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    return config()['trust_forwarded_proto'] && $forwarded === 'https';
}

// --- Admin password -------------------------------------------------------------------------
// One password, no username. The server generates it; it is stored only as a hash in the
// settings table. Setting it needs the installation code the server writes to var/setup.code,
// so only someone with access to the server's files can do it. Lost it? Delete the row
// admin_password_hash from settings (e.g. in phpMyAdmin): the next visit to /admin asks for a
// new installation code, written to the same file.

function setup_code_file(): string
{
    $file = (string) config()['setup_code_file'];
    return $file !== '' ? $file : dirname(__DIR__) . '/var/setup.code';
}

/**
 * The installation code (letters and digits only), created in its file when there is none.
 * '' when the server cannot create the file or it holds fewer than 12 letters and digits.
 */
function setup_code(): string
{
    $file = setup_code_file();
    if (!is_file($file)) {
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0700, true);
        }
        // 'x': only one request creates it; another one that loses the race reads the winner's code.
        if ($h = @fopen($file, 'x')) {
            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            $code = '';
            for ($i = 0; $i < 16; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            fwrite($h, implode('-', str_split($code, 4)) . "\n");
            fclose($h);
            @chmod($file, 0600);
        }
    }
    $code = setup_code_normalize((string) @file_get_contents($file));
    return strlen($code) >= 12 ? $code : '';
}

/** "abcd-efgh ijkl" → "ABCDEFGHIJKL": dashes, spaces and case do not matter. */
function setup_code_normalize(string $code): string
{
    return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
}

function setup_code_matches(string $typed): bool
{
    $code = setup_code();
    return $code !== '' && hash_equals($code, setup_code_normalize($typed));
}

/** Used once: deleted when the admin password is set. */
function forget_setup_code(): void
{
    @unlink(setup_code_file());
}

function admin_hash(): string
{
    return setting('admin_password_hash') ?? '';
}

/** Changes whenever the password changes, which signs out every other session. */
function admin_epoch(): int
{
    return (int) (setting('admin_epoch') ?? 0);
}

function generate_admin_password(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $pw = '';
    for ($i = 0; $i < 24; $i++) {
        $pw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $pw;
}

function store_admin_password(string $password): int
{
    set_setting('admin_password_hash', password_hash($password, PASSWORD_DEFAULT));
    $epoch = admin_epoch() + 1;
    set_setting('admin_epoch', (string) $epoch);
    return $epoch;
}
