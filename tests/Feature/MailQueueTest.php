<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\MailQueueRepository;
use App\Repositories\UserRepository;
use App\Services\MailQueueWorker;
use App\Services\MailService;
use Psr\Log\LoggerInterface;
use Tests\DatabaseTestCase;

/**
 * Email under MAIL_MAILER=smtp is queued at request time and delivered by
 * MailQueueWorker - never sent inside the request.
 */
final class MailQueueTest extends DatabaseTestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    private function mailService(array $overrides): MailService
    {
        $container = $this->app()->getContainer();

        return new MailService(
            $overrides + $container->get('settings')['mail'],
            $container->get(LoggerInterface::class),
            $container->get(MailQueueRepository::class),
        );
    }

    private function queue(): MailQueueRepository
    {
        return $this->app()->getContainer()->get(MailQueueRepository::class);
    }

    /** @return array<string, mixed> */
    private function onlyJob(): array
    {
        $rows = $this->pdo()->query('SELECT * FROM mail_queue')->fetchAll();
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function queueOnePasswordResetEmail(): void
    {
        $userId = $this->createUser('ada@example.test');
        $user   = $this->app()->getContainer()->get(UserRepository::class)->findById($userId);

        // Port 1 on localhost: if anything tried to talk SMTP inline, this
        // would fail (and slowly) - queueing must not touch the network.
        $started = microtime(true);
        $this->mailService(['driver' => 'smtp', 'host' => '127.0.0.1', 'port' => 1])
            ->sendPasswordReset($user, 'reset-token');

        self::assertLessThan(1.0, microtime(true) - $started, 'Queueing must not open an SMTP connection.');
    }

    public function testSmtpMailIsQueuedNotSentInline(): void
    {
        $this->queueOnePasswordResetEmail();

        $job = $this->onlyJob();
        self::assertSame('pending', $job['status']);
        self::assertSame('ada@example.test', $job['to_email']);
        self::assertSame('password-reset', $job['template']);
        self::assertStringContainsString('reset-token', (string) $job['html']);
    }

    public function testTheWorkerDeliversQueuedMail(): void
    {
        $this->queueOnePasswordResetEmail();

        $container = $this->app()->getContainer();
        $worker    = new MailQueueWorker(
            $this->queue(),
            $this->mailService(['driver' => 'log']),
            $container->get(LoggerInterface::class),
        );

        self::assertSame(['sent' => 1, 'retrying' => 0, 'failed' => 0], $worker->runOnce());

        $job = $this->onlyJob();
        self::assertSame('sent', $job['status']);
        self::assertNotNull($job['sent_at']);

        // Nothing left to claim.
        self::assertSame(['sent' => 0, 'retrying' => 0, 'failed' => 0], $worker->runOnce());
    }

    public function testAFailedDeliveryIsRetriedLaterThenAbandoned(): void
    {
        $this->queueOnePasswordResetEmail();

        $container = $this->app()->getContainer();
        $worker    = new MailQueueWorker(
            $this->queue(),
            $this->mailService(['driver' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'encryption' => '']),
            $container->get(LoggerInterface::class),
        );

        self::assertSame(['sent' => 0, 'retrying' => 1, 'failed' => 0], $worker->runOnce());

        $job = $this->onlyJob();
        self::assertSame('pending', $job['status']);
        self::assertSame(1, (int) $job['attempts']);
        self::assertNotEmpty($job['last_error']);

        // Backed off: not due again yet.
        self::assertSame(['sent' => 0, 'retrying' => 0, 'failed' => 0], $worker->runOnce());

        // Pretend every backoff has elapsed, up to the final attempt.
        for ($attempt = 2; $attempt <= MailQueueWorker::MAX_ATTEMPTS; $attempt++) {
            $this->pdo()->exec('UPDATE mail_queue SET available_at = NOW() - INTERVAL 1 SECOND');
            $worker->runOnce();
        }

        $job = $this->onlyJob();
        self::assertSame('failed', $job['status']);
        self::assertSame(MailQueueWorker::MAX_ATTEMPTS, (int) $job['attempts']);
    }

    public function testAJobAbandonedMidSendIsReclaimed(): void
    {
        $this->queueOnePasswordResetEmail();

        // A worker claimed it and died 15 minutes ago.
        $this->pdo()->exec("UPDATE mail_queue SET status = 'sending', claim_token = 'dead', claimed_at = NOW() - INTERVAL 15 MINUTE");

        self::assertCount(1, $this->queue()->claimBatch(10));
    }

    public function testRequestsEnqueueInsteadOfSendingWhenSmtpIsConfigured(): void
    {
        // The container's MailService is the one every request uses: under
        // smtp it must carry the queue (wired in config/dependencies.php).
        $this->pdo()->exec(
            "INSERT INTO settings (`key`, `value`) VALUES ('smtp.driver', 'smtp')
             ON DUPLICATE KEY UPDATE `value` = 'smtp'"
        );

        try {
            $this->createUser('ada@example.test');
            $response = $this->request('POST', '/api/v1/auth/forgot-password', ['email' => 'ada@example.test']);

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('pending', $this->onlyJob()['status']);
        } finally {
            $this->pdo()->exec("DELETE FROM settings WHERE `key` = 'smtp.driver'");
        }
    }
}
