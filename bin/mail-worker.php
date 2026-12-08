<?php

declare(strict_types=1);

/**
 * Background email delivery - drains the mail_queue table (see
 * App\Services\MailQueueWorker).
 *
 *   php bin/mail-worker.php                Send everything due, then exit (for cron)
 *   php bin/mail-worker.php --loop         Keep running, polling every few seconds
 *   php bin/mail-worker.php --limit=100    Jobs per batch (default 50)
 *   php bin/mail-worker.php --sleep=5      Seconds between polls in --loop mode
 *   php bin/mail-worker.php --status       Show queue counts and exit
 *
 * Scheduling (pick one):
 *   Linux cron:      * * * * * cd /path/to/task-tracker-api && php bin/mail-worker.php >> storage/logs/mail-worker.log 2>&1
 *   Windows (XAMPP): schtasks /Create /SC MINUTE /MO 1 /TN "TaskTracker Mail" ^
 *                      /TR "C:\xampp\php\php.exe C:\xampp\htdocs\task-tracker-api\bin\mail-worker.php"
 *
 * Several workers may run at once safely (each claims its own batch). In
 * --loop mode SMTP settings edited in Settings > SMTP are picked up only
 * after a restart; the one-shot cron mode reads them fresh every run.
 */

use App\Repositories\MailQueueRepository;
use App\Services\MailQueueWorker;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';

$options = [];

foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $matches) === 1) {
        $options[$matches[1]] = $matches[2] ?? true;
    }
}

$limit = max(1, (int) ($options['limit'] ?? 50));
$sleep = max(1, (int) ($options['sleep'] ?? 5));

$app       = (require dirname(__DIR__) . '/config/bootstrap.php')();
$container = $app->getContainer();

if (isset($options['status'])) {
    foreach ($container->get(MailQueueRepository::class)->counts() as $status => $count) {
        echo sprintf("%-8s %d\n", $status, $count);
    }

    exit(0);
}

/** @var MailQueueWorker $worker */
$worker = $container->get(MailQueueWorker::class);

$running = true;

if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$running): void { $running = false; });
    pcntl_signal(SIGINT, static function () use (&$running): void { $running = false; });
}

do {
    // Drain everything currently due, batch by batch, before sleeping.
    do {
        $result = $worker->runOnce($limit);
        $handled = $result['sent'] + $result['retrying'] + $result['failed'];

        if ($handled > 0) {
            echo sprintf(
                "[%s] sent=%d retrying=%d failed=%d\n",
                gmdate('Y-m-d H:i:s'),
                $result['sent'],
                $result['retrying'],
                $result['failed'],
            );
        }
    } while ($handled >= $limit && $running);

    if (!isset($options['loop'])) {
        break;
    }

    sleep($sleep);
} while ($running);

$purged = $worker->purgeSent();

if ($purged > 0) {
    echo sprintf("[%s] purged %d sent job(s) older than 30 days\n", gmdate('Y-m-d H:i:s'), $purged);
}
