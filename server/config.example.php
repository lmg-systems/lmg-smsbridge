<?php
// lg-smsbridge configuration. Copy to config.php (outside the public folder) or point
// the SMSBRIDGE_CONFIG environment variable to it. Never commit the real file.

return [
    'db' => [
        'dsn' => 'mysql:host=localhost;dbname=ACCOUNT_smsbridge;charset=utf8mb4',
        'user' => 'ACCOUNT_smsbridge',
        'password' => 'CHANGE-ME',
    ],
    // php bin/hash-password.php
    'admin_password_hash' => '',

    // Sending limits per phone — protect the SIM from the operator's fair-use rules.
    'min_interval_seconds' => 10,
    'daily_cap' => 200,

    // 'poll_seconds' => 5,
    // 'lease_seconds' => 120,
    // 'max_attempts' => 3,
    // 'message_ttl_seconds' => 3600,
    // 'keep_text' => false,
    // 'retention_days' => 30,
];
