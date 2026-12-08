<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Outgoing email waiting for bin/mail-worker.php - see
 * 026_create_mail_queue_table.sql for the lifecycle and the claim scheme.
 */
final class MailQueueRepository extends AbstractRepository
{
    public function enqueue(string $toEmail, string $toName, string $subject, string $template, string $html): int
    {
        return $this->insert('mail_queue', [
            'to_email' => mb_substr($toEmail, 0, 255),
            'to_name'  => mb_substr($toName, 0, 255),
            'subject'  => mb_substr($subject, 0, 255),
            'template' => mb_substr($template, 0, 100),
            'html'     => $html,
        ]);
    }

    /**
     * Atomically take up to $limit due jobs for one worker run, counting the
     * attempt as it goes. A job left in 'sending' longer than $staleAfterSeconds
     * belongs to a worker that died mid-send and is taken over.
     *
     * @return list<array{id:int, to_email:string, to_name:string, subject:string, template:string, html:string, attempts:int}>
     */
    public function claimBatch(int $limit, int $staleAfterSeconds = 600): array
    {
        $token = bin2hex(random_bytes(16));

        // LIMIT is inlined as a cast int: native prepares reject a bound
        // string there, and the value never comes from user input.
        $this->execute(
            sprintf(
                "UPDATE mail_queue
                 SET status = 'sending', claim_token = :token, claimed_at = NOW(), attempts = attempts + 1
                 WHERE (status = 'pending' AND available_at <= NOW())
                    OR (status = 'sending' AND claimed_at < NOW() - INTERVAL :stale SECOND)
                 ORDER BY id ASC
                 LIMIT %d",
                max(1, $limit),
            ),
            ['token' => $token, 'stale' => $staleAfterSeconds],
        );

        $rows = $this->fetchAll(
            'SELECT id, to_email, to_name, subject, template, html, attempts
             FROM mail_queue WHERE claim_token = :token AND status = \'sending\' ORDER BY id ASC',
            ['token' => $token],
        );

        return array_map(static fn (array $row): array => [
            'id'       => (int) $row['id'],
            'to_email' => (string) $row['to_email'],
            'to_name'  => (string) $row['to_name'],
            'subject'  => (string) $row['subject'],
            'template' => (string) $row['template'],
            'html'     => (string) $row['html'],
            'attempts' => (int) $row['attempts'],
        ], $rows);
    }

    public function markSent(int $id): void
    {
        $this->execute(
            "UPDATE mail_queue SET status = 'sent', sent_at = NOW(), claim_token = NULL, last_error = NULL WHERE id = :id",
            ['id' => $id],
        );
    }

    /**
     * Put a failed job back in the queue after $retryInSeconds, or give up on
     * it for good ('failed') once $giveUp is true.
     */
    public function markFailed(int $id, string $error, int $retryInSeconds, bool $giveUp): void
    {
        $this->execute(
            "UPDATE mail_queue
             SET status = :status, claim_token = NULL, last_error = :error,
                 available_at = NOW() + INTERVAL :retry SECOND
             WHERE id = :id",
            [
                'status' => $giveUp ? 'failed' : 'pending',
                'error'  => mb_substr($error, 0, 1000),
                'retry'  => max(0, $retryInSeconds),
                'id'     => $id,
            ],
        );
    }

    /** Delete delivered jobs older than $days - the HTML bodies are not worth keeping forever. */
    public function purgeSent(int $days = 30): int
    {
        return $this->execute(
            "DELETE FROM mail_queue WHERE status = 'sent' AND sent_at < NOW() - INTERVAL :days DAY",
            ['days' => $days],
        );
    }

    /** @return array{pending:int, sending:int, sent:int, failed:int} */
    public function counts(): array
    {
        $counts = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0];

        foreach ($this->fetchAll('SELECT status, COUNT(*) AS n FROM mail_queue GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }
}
