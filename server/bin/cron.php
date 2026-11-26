<?php
// lg-smsbridge — run every minute from cron:
//   * * * * *  php /home/ACCOUNT/lg-smsbridge/server/bin/cron.php

declare(strict_types=1);

namespace SmsBridge;

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/queue.php';

ensure_schema();
housekeeping();
run_callbacks(200);
purge();
