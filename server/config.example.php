<?php
// lg-smsbridge configuration. Copy to config.php (outside the public folder) or point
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

    // 'poll_seconds' => 5,
    // 'lease_seconds' => 120,
    // 'max_attempts' => 3,
    // Lockout after failed sign-ins (admin, clients, pairing codes, phone tokens):
    // this many failures from one IP within the window lock that IP for lockout_seconds.
    // 'lockout_failures' => 5,     // 0 = off
    // 'lockout_window' => 900,
    // 'lockout_seconds' => 900,
    // 'keep_text' => false,
    // 'retention_days' => 30,
];
