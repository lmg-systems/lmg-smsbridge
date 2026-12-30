<?php
// lmg-smsbridge configuration. Copy to config.php (outside the public folder) or point
// the SMSBRIDGE_CONFIG environment variable to it. Never commit the real file.

return [
    'db' => [
        'dsn' => 'mysql:host=localhost;dbname=ACCOUNT_smsbridge;charset=utf8mb4',
        'user' => 'ACCOUNT_smsbridge',
        'password' => 'CHANGE-ME',
    ],
    // The admin password is not set here: the first visit to /admin generates it.

    // Starting limits for new phones (then edited per phone in the admin page) —
    // they protect the SIM from the operator's fair-use rules.
    'min_interval_seconds' => 10,
    'daily_cap' => 200,
    // Starting message lifetime for new clients, in seconds (0 = never expires).
    // 'message_ttl_seconds' => 3600,

    // Country code for numbers that clients send without + or 00 (e.g. 912345678 → +351912345678).
    // Empty = such numbers are read as international (351912345678 → +351912345678).
    // 'default_country_code' => '351',

    // What one client may queue: numbers per request, and messages waiting (over that → 429; 0 = no limit).
    // 'max_recipients' => 100,
    // 'max_queued_per_client' => 1000,

    // 'poll_seconds' => 5,
    // 'lease_seconds' => 120,
    // 'uncertain_seconds' => 600,   // a phone silent after taking a message: wait this long for its report
    // 'alert_cron_minutes' => 5,    // dashboard and /health warnings
    // 'alert_queue_minutes' => 15,
    // 'max_attempts' => 3,
    // Lockout after failed sign-ins (admin, clients, pairing codes, phone tokens):
    // this many failures from one IP within the window lock that IP for lockout_seconds.
    // 'lockout_failures' => 5,     // 0 = off
    // 'lockout_window' => 900,
    // 'lockout_seconds' => 900,
    // Message text is stored encrypted; each client chooses how many days it is kept (new clients start with text_days).
    // The key is created once in var/text.key (back it up with the database) unless text_key is set.
    // 'text_days' => 90,
    // 'text_key' => '',               // base64 of 32 bytes, instead of the key file
    // 'text_key_file' => '',          // another place for the key file
    // 'keep_text' => false,           // true = keep all text until the message row is deleted
    // Incoming SMS (replies): see docs/inbound-sms.md.
    // 'inbound_link_days' => 7,        // a reply links to a message sent to that number within this many days
    // 'inbound_unassigned_days' => 7,  // unassigned messages are deleted after this many days
    // 'inbound_per_minute' => 120,     // per phone
    // 'optout_keywords' => ['STOP', 'PARAR', 'SAIR', 'CANCELAR', 'UNSUBSCRIBE'],
    // 'optin_keywords' => ['START', 'INICIAR'],
    // 'allow_private_callbacks' => false,  // true only for tests on a local network
    // Plain HTTP is refused (API, phones, sign-in) and pages are redirected to HTTPS:
    // 'require_https' => true,             // false only for tests on a local network
    // 'trust_forwarded_proto' => false,    // true behind a proxy that ends HTTPS (e.g. Cloudflare)
    // 'setup_code_file' => '',             // installation code for the first visit (default var/setup.code)
    // 'retention_days' => 90,
];
