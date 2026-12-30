<?php
// lmg-smsbridge — run every minute from cron:
//   * * * * *  php /home/ACCOUNT/lmg-smsbridge/server/bin/cron.php

declare(strict_types=1);

namespace SmsBridge;

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/queue.php';
require dirname(__DIR__) . '/src/inbound.php';

ensure_schema();
// The dashboard and /health warn when this stops.
set_setting('cron_at', (string) time());
housekeeping();
run_callbacks(200);
run_inbound(200);
purge();
purge_inbound();
