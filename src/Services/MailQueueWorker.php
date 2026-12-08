<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\MailQueueRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Drains mail_queue: claims a batch, delivers each job through MailService,
 * and records the outcome. Driven by bin/mail-worker.php.
 *
 * A failed job is retried with growing backoff (1, 2, 4, 8 minutes...) and
 * abandoned as 'failed' after MAX_ATTEMPTS - its last_error stays on the row
 * for diagnosis.
 */
final class MailQueueWorker extends AbstractService
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly MailQueueRepository $queue,
        private readonly MailService $mail,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Process at most $limit due jobs.
     *
     * @return array{sent:int, retrying:int, failed:int}
     */
    public function runOnce(int $limit = 50): array
    {
        $result = ['sent' => 0, 'retrying' => 0, 'failed' => 0];

        foreach ($this->queue->claimBatch($limit) as $job) {
            try {
                $this->mail->deliverQueued($job);
                $this->queue->markSent($job['id']);
                $result['sent']++;
            } catch (Throwable $e) {
                $giveUp = $job['attempts'] >= self::MAX_ATTEMPTS;

                $this->queue->markFailed($job['id'], $e->getMessage(), self::backoffSeconds($job['attempts']), $giveUp);

                $this->logger->error($giveUp ? 'Email permanently failed' : 'Email delivery failed; will retry', [
                    'mail_queue_id' => $job['id'],
                    'to'            => $job['to_email'],
                    'template'      => $job['template'],
                    'attempt'       => $job['attempts'],
                    'error'         => $e->getMessage(),
                ]);

                $result[$giveUp ? 'failed' : 'retrying']++;
            }
        }

        return $result;
    }

    public function purgeSent(int $days = 30): int
    {
        return $this->queue->purgeSent($days);
    }

    /** 60s after the 1st attempt, then 120s, 240s, ... capped at one hour. */
    public static function backoffSeconds(int $attempt): int
    {
        return min(3600, 60 * (2 ** max(0, $attempt - 1)));
    }
}
