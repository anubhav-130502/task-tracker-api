<?php

declare(strict_types=1);

/**
 * Removes uploaded files that belong to tasks deleted more than N days ago.
 *
 *   php bin/purge-attachments.php              Delete files of tasks deleted 30+ days ago
 *   php bin/purge-attachments.php --days=7     Use a different grace period
 *   php bin/purge-attachments.php --dry-run    List what would be deleted, delete nothing
 *
 * Deleting a task (or its board/project) is a soft delete, so its files are
 * kept for the grace period in case it needs restoring by hand; after that
 * they only take up space. An attachment deleted on its own is removed from
 * disk immediately and needs nothing from this script.
 *
 * Safe to run repeatedly (e.g. daily from cron / Task Scheduler): a file
 * already gone is skipped. Database rows are kept as a record.
 */

use App\Repositories\AttachmentRepository;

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

$days   = max(1, (int) ($options['days'] ?? 30));
$dryRun = isset($options['dry-run']);

$app   = (require dirname(__DIR__) . '/config/bootstrap.php')();
$files = $app->getContainer()->get(AttachmentRepository::class)->filesOfTasksDeletedBefore($days);

$uploadsRoot = realpath(base_path('storage/uploads'));
$deleted     = 0;
$bytes       = 0;

foreach ($files as $file) {
    $path = base_path($file['storage_path']);
    $real = realpath($path);

    // Only ever delete inside storage/uploads, whatever the row says.
    if ($real === false || $uploadsRoot === false || !str_starts_with($real, $uploadsRoot . DIRECTORY_SEPARATOR)) {
        continue;
    }

    $size = (int) filesize($real);

    if ($dryRun) {
        echo "would delete: {$file['storage_path']} ({$size} bytes)\n";
    } elseif (!@unlink($real)) {
        fwrite(STDERR, "could not delete: {$file['storage_path']}\n");

        continue;
    }

    $deleted++;
    $bytes += $size;
}

echo sprintf(
    "%s %d file(s), %.1f MB, of tasks deleted more than %d day(s) ago.\n",
    $dryRun ? 'Would delete' : 'Deleted',
    $deleted,
    $bytes / 1048576,
    $days,
);
