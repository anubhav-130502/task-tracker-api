<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use App\Repositories\MailQueueRepository;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Sends every notification email the product defines: a task was assigned,
 * reassigned, or completed; a comment was added; someone was mentioned; a
 * due date changed; a password reset was requested. Every public method
 * here corresponds to exactly one of those events and is called from
 * TaskService, CommentService or PasswordResetService right after the
 * triggering change is persisted.
 *
 * A failed or misconfigured mailer must never break the request that
 * triggered it - assigning a task has to succeed whether or not the email
 * about it does - so every failure path here is caught and logged, never
 * rethrown.
 *
 * With MAIL_MAILER=log (the default - see .env), nothing is actually sent:
 * the rendered HTML is written to storage/logs/mail/ instead, so the
 * templates and every trigger can be exercised without real SMTP credentials.
 *
 * With MAIL_MAILER=smtp, nothing is sent during the request either: each
 * email is rendered and put on the mail_queue table, and bin/mail-worker.php
 * delivers it in the background (see MailQueueWorker). Talking to an SMTP
 * server takes from hundreds of milliseconds to many seconds per message, and
 * a single card move can notify half a dozen people - doing that inline made
 * drag-and-drop visibly slow and let a hung mail server hang the API.
 */
final class MailService extends AbstractService
{
    /**
     * @param array<string, mixed> $settings The 'mail' settings block.
     */
    public function __construct(
        private readonly array $settings,
        private readonly LoggerInterface $logger,
        private readonly ?MailQueueRepository $queue = null,
    ) {
    }

    /**
     * @param array{email?: string, full_name?: string} $recipient
     */
    public function sendTaskAssigned(array $recipient, Task $task, User $actor): void
    {
        $this->send($recipient, $task, sprintf('You were assigned %s', $task->taskKey), 'task-assigned', [
            'actor_name' => $this->displayName($actor),
        ]);
    }

    /**
     * @param array{email?: string, full_name?: string} $recipient
     */
    public function sendTaskReassigned(array $recipient, Task $task, User $actor, ?string $previousAssigneeName): void
    {
        $this->send($recipient, $task, sprintf('%s was reassigned to you', $task->taskKey), 'task-reassigned', [
            'actor_name'             => $this->displayName($actor),
            'previous_assignee_name' => $previousAssigneeName ?? 'Unassigned',
        ]);
    }

    /**
     * @param array{email?: string, full_name?: string} $recipient
     */
    public function sendTaskCompleted(array $recipient, Task $task, User $actor): void
    {
        $this->send($recipient, $task, sprintf('%s was completed', $task->taskKey), 'task-completed', [
            'actor_name' => $this->displayName($actor),
        ]);
    }

    /**
     * @param array{email?: string, full_name?: string} $recipient
     */
    public function sendTaskStatusChanged(
        array $recipient,
        Task $task,
        User $actor,
        string $previousStatusName,
        string $newStatusName,
    ): void {
        $this->send($recipient, $task, sprintf('%s moved to %s', $task->taskKey, $newStatusName), 'task-status-changed', [
            'actor_name'      => $this->displayName($actor),
            'previous_status' => $previousStatusName,
            'new_status'      => $newStatusName,
        ]);
    }

    /**
     * @param array{email?: string, full_name?: string} $recipient
     */
    public function sendCommentAdded(array $recipient, Task $task, User $actor, string $commentBody): void
    {
        $this->send($recipient, $task, sprintf('New comment on %s', $task->taskKey), 'comment-added', [
            'actor_name'      => $this->displayName($actor),
            'comment_excerpt' => $this->excerpt($commentBody),
        ]);
    }

    /**
     * @param array{email?: string, full_name?: string} $recipient
     */
    public function sendMention(array $recipient, Task $task, User $actor, string $commentBody): void
    {
        $this->send($recipient, $task, sprintf('%s mentioned you on %s', $this->displayName($actor), $task->taskKey), 'mentioned', [
            'actor_name'      => $this->displayName($actor),
            'comment_excerpt' => $this->excerpt($commentBody),
        ]);
    }

    /**
     * @param array{email?: string, full_name?: string} $recipient
     */
    public function sendDueDateChanged(array $recipient, Task $task, User $actor, ?string $previousDueDate, ?string $newDueDate): void
    {
        $this->send($recipient, $task, sprintf('Due date changed for %s', $task->taskKey), 'due-date-changed', [
            'actor_name'        => $this->displayName($actor),
            'previous_due_date' => $previousDueDate !== null ? $this->formatDate($previousDueDate) : 'None',
            'new_due_date'      => $newDueDate !== null ? $this->formatDate($newDueDate) : 'None',
        ]);
    }

    // ------------------------------------------------------------- core

    /**
     * @param array{email?: string, full_name?: string} $recipient
     * @param array<string, string>                     $data
     */
    private function send(array $recipient, Task $task, string $subject, string $template, array $data): void
    {
        $email = trim((string) ($recipient['email'] ?? ''));

        if ($email === '') {
            return;
        }

        $name = trim((string) ($recipient['full_name'] ?? '')) ?: $email;

        $this->dispatch($email, $name, $subject, $template, $data + [
            'recipient_name' => $name,
            'task_key'       => $task->taskKey,
            'task_title'     => $task->title,
            'task_url'       => sprintf('%s/projects/%d/boards/%d', $this->settings['frontend_url'], $task->projectId, $task->boardId),
            'app_name'       => (string) ($this->settings['from_name'] ?: 'Task Tracker'),
        ]);
    }

    /**
     * The one mail trigger with no Task behind it - called from
     * PasswordResetService::requestReset() right after a reset token is
     * issued. Same failure-never-propagates contract as send(): a broken
     * mailer must not stop the caller from getting its (always-successful,
     * enumeration-safe) response.
     */
    public function sendPasswordReset(User $user, string $token): void
    {
        $email = trim($user->email);

        if ($email === '') {
            return;
        }

        $name = $this->displayName($user);

        $this->dispatch($email, $name, 'Reset your password', 'password-reset', [
            'recipient_name' => $name,
            'reset_url'      => sprintf('%s/reset-password?token=%s', $this->settings['frontend_url'], $token),
            'app_name'       => (string) ($this->settings['from_name'] ?: 'Task Tracker'),
            'footer_note'    => 'You\'re receiving this because a password reset was requested for your account. '
                . 'If you did not request this, you can safely ignore this email.',
        ]);
    }

    /**
     * @param array<string, string> $data
     */
    private function dispatch(string $email, string $name, string $subject, string $template, array $data): void
    {
        try {
            $html = $this->render($template, $data + ['subject' => $subject]);
        } catch (Throwable $e) {
            $this->logger->error('Failed to render mail template', [
                'template' => $template,
                'error'    => $e->getMessage(),
            ]);

            return;
        }

        if ($this->isLogDriver()) {
            $this->writeToLog($email, $template, $subject, $html);

            return;
        }

        if ($this->queue === null) {
            // No queue wired (a bare construction outside the container):
            // fall back to sending inline rather than dropping the email.
            try {
                $this->deliverNow($email, $name, $subject, $html, $template);
            } catch (Throwable $e) {
                $this->logger->error('Failed to send email', ['to' => $email, 'template' => $template, 'error' => $e->getMessage()]);
            }

            return;
        }

        try {
            $id = $this->queue->enqueue($email, $name, $subject, $template, $html);

            $this->logger->info('Email queued', ['to' => $email, 'template' => $template, 'mail_queue_id' => $id]);
        } catch (Throwable $e) {
            // Same contract as a failed send: the triggering action still
            // succeeds, the failure is logged.
            $this->logger->error('Failed to queue email', [
                'to'       => $email,
                'template' => $template,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * Deliver one already-rendered job from mail_queue - called only by
     * MailQueueWorker. Unlike everything triggered from a request, this
     * THROWS on failure, so the worker can tell a delivered job from one to
     * retry.
     *
     * @param array{to_email:string, to_name:string, subject:string, template:string, html:string} $job
     */
    public function deliverQueued(array $job): void
    {
        if ($this->isLogDriver()) {
            $this->writeToLog($job['to_email'], $job['template'], $job['subject'], $job['html']);

            return;
        }

        $this->deliverNow($job['to_email'], $job['to_name'], $job['subject'], $job['html'], $job['template']);
    }

    private function isLogDriver(): bool
    {
        return (string) $this->settings['driver'] === 'log';
    }

    /**
     * One synchronous SMTP send. Throws RuntimeException (carrying PHPMailer's
     * own diagnosis) on any failure - callers decide whether that is fatal.
     */
    private function deliverNow(string $toEmail, string $toName, string $subject, string $html, string $template): void
    {
        $mailer = $this->configuredMailer();

        try {
            $mailer->setFrom((string) $this->settings['from_address'], (string) $this->settings['from_name']);
            $mailer->addAddress($toEmail, $toName);

            $mailer->isHTML(true);
            $mailer->Subject = $subject;
            $mailer->Body    = $html;
            $mailer->AltBody = $this->toPlainText($html);

            $mailer->send();
        } catch (PHPMailerException $e) {
            throw new RuntimeException($mailer->ErrorInfo !== '' ? $mailer->ErrorInfo : $e->getMessage(), 0, $e);
        }

        $this->logger->info('Email sent', ['to' => $toEmail, 'template' => $template]);
    }

    /**
     * A deliberate SMTP connectivity check from the Settings page - unlike
     * every other send in this class, a failure here must reach the admin
     * verbatim (that is the whole point of "test"), so this lets
     * PHPMailerException propagate instead of catching and logging it.
     */
    public function sendTest(string $toEmail, string $toName): void
    {
        $mailer = $this->configuredMailer();

        $mailer->setFrom((string) $this->settings['from_address'], (string) $this->settings['from_name']);
        $mailer->addAddress($toEmail, $toName);

        $mailer->isHTML(true);
        $mailer->Subject = 'Task Tracker - SMTP test email';
        $mailer->Body    = '<p>If you can read this, your SMTP settings are working.</p>';
        $mailer->AltBody = 'If you can read this, your SMTP settings are working.';

        $mailer->send();

        $this->logger->info('Test email sent', ['to' => $toEmail]);
    }

    /**
     * The connection/auth setup shared by every real send - deliver() and
     * sendTest() differ only in recipient, subject and body.
     */
    private function configuredMailer(): PHPMailer
    {
        $mailer = new PHPMailer(true);

        $mailer->isSMTP();
        $mailer->Host = (string) $this->settings['host'];
        $mailer->Port = (int) $this->settings['port'];

        $username = (string) $this->settings['username'];
        $mailer->SMTPAuth = $username !== '';

        if ($mailer->SMTPAuth) {
            $mailer->Username = $username;
            $mailer->Password = (string) $this->settings['password'];
        }

        $encryption = (string) $this->settings['encryption'];

        if ($encryption !== '') {
            $mailer->SMTPSecure = $encryption;
        }

        $mailer->CharSet = PHPMailer::CHARSET_UTF8;

        // PHPMailer's default is 300 seconds. Sends now happen in the worker
        // rather than a request, but one unreachable host should still fail
        // fast enough not to stall the whole batch behind it.
        $mailer->Timeout = 20;

        return $mailer;
    }

    private function writeToLog(string $toEmail, string $template, string $subject, string $html): void
    {
        $dir = base_path('storage/logs/mail');

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->logger->error('Could not create mail log directory', ['dir' => $dir]);

            return;
        }

        $filename = sprintf(
            '%s_%s_%s.html',
            date('Y-m-d_His'),
            $template,
            preg_replace('/[^a-z0-9]+/i', '-', $toEmail) ?? 'recipient',
        );

        file_put_contents($dir . '/' . $filename, $html);

        $this->logger->info('Email logged (MAIL_MAILER=log)', [
            'to'       => $toEmail,
            'template' => $template,
            'subject'  => $subject,
            'file'     => $filename,
        ]);
    }

    // --------------------------------------------------------- templating

    /**
     * @param array<string, string> $data
     */
    private function render(string $template, array $data): string
    {
        $contentPath = base_path("resources/mail/{$template}.php");
        $layoutPath  = base_path('resources/mail/layout.php');

        if (!is_file($contentPath)) {
            throw new RuntimeException("Missing mail template: {$template}");
        }

        $content = $this->renderFile($contentPath, $data);

        return $this->renderFile($layoutPath, $data + ['content' => $content]);
    }

    /**
     * @param array<string, string> $vars Every key becomes a variable the
     *                                    included template can reference
     *                                    directly, e.g. $task_key. Templates
     *                                    escape with e() (see functions.php)
     *                                    themselves - nothing here does it
     *                                    for them, since some values (like
     *                                    the pre-built content HTML passed
     *                                    into layout.php) must NOT be escaped.
     */
    private function renderFile(string $path, array $vars): string
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        include $path;

        return (string) ob_get_clean();
    }

    private function excerpt(string $body, int $limit = 240): string
    {
        // @[Full Name] is the editor's raw storage syntax for a mention (see
        // CommentService::MENTION_PATTERN); an email excerpt should read the
        // way the comment displays in the app, not show the markup.
        $readable = (string) preg_replace('/@\[([^\]]{1,100})\]/u', '@$1', $body);
        $plain    = trim((string) preg_replace('/\s+/', ' ', strip_tags($readable)));

        return mb_strlen($plain) > $limit ? mb_substr($plain, 0, $limit - 1) . '…' : $plain;
    }

    private function formatDate(string $date): string
    {
        $timestamp = strtotime($date);

        return $timestamp === false ? $date : date('M j, Y', $timestamp);
    }

    private function toPlainText(string $html): string
    {
        $withBreaks = (string) preg_replace('/<(br|\/p|\/div|\/li)\s*\/?>/i', "\n", $html);

        return trim(html_entity_decode(strip_tags($withBreaks), ENT_QUOTES, 'UTF-8'));
    }

    private function displayName(User $user): string
    {
        return trim($user->firstName . ' ' . $user->lastName) ?: $user->email;
    }
}
