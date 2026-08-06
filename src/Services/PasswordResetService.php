<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\TooManyRequestsException;
use App\Exceptions\ValidationException;
use App\Models\User;
use App\Repositories\PasswordResetRepository;
use App\Repositories\UserRepository;
use Psr\Log\LoggerInterface;

/**
 * Forgot / reset / change password.
 *
 * Two rules run through all three flows:
 *   1. Never reveal whether an email address has an account.
 *   2. Any password change ends every existing session, because a password
 *      change is how a user reacts to a suspected compromise.
 */
final class PasswordResetService extends AbstractService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordResetRepository $resets,
        private readonly PasswordService $passwords,
        private readonly AuthService $auth,
        private readonly MailService $mail,
        private readonly LoggerInterface $logger,
        private readonly int $tokenTtl,
        private readonly int $throttleSeconds,
        private readonly RateLimiterService $rateLimiter,
        private readonly int $ipMaxAttempts,
        private readonly int $ipWindowSeconds,
    ) {
    }

    /**
     * Begin a reset.
     *
     * Always reports success to the caller. Whether the account exists, is
     * suspended, or is being throttled is never disclosed -- otherwise this
     * endpoint becomes a way to enumerate registered users.
     *
     * @return string|null The raw token when one was issued, for the caller to
     *                     email. Never returned to an API client in production.
     */
    public function requestReset(string $email, ?string $ip, ?string $userAgent): ?string
    {
        // IP-wide throttle: independent of the per-account one below, so one
        // caller can't mass-trigger reset emails across many different
        // accounts. Applies before the account lookup - it doesn't depend on
        // whether the account exists, so it can't be used to enumerate one.
        if ($ip !== null && $this->rateLimiter->tooManyAttempts('password-reset:ip:' . $ip, $this->ipMaxAttempts, $this->ipWindowSeconds)) {
            $this->logger->warning('Password reset throttled by IP', ['ip' => $ip]);

            throw new TooManyRequestsException('Too many password reset requests. Please try again in a few minutes.');
        }

        $user = $this->users->findByEmail($email);

        if ($user === null || !$user->isActive()) {
            $this->logger->info('Password reset requested for unknown or inactive account', ['email' => $email]);

            return null;
        }

        if ($this->isThrottled($user->id)) {
            $this->logger->info('Password reset throttled', ['user_id' => $user->id]);

            return null;
        }

        // Only the newest link may work.
        $this->resets->invalidateAllForUser($user->id);

        $token = bin2hex(random_bytes(32));

        $this->resets->store(
            userId:    $user->id,
            tokenHash: $this->hashToken($token),
            expiresAt: gmdate('Y-m-d H:i:s', time() + $this->tokenTtl),
            ipAddress: $ip,
            userAgent: $userAgent,
        );

        $this->mail->sendPasswordReset($user, $token);

        $this->logger->info('Password reset token issued', ['user_id' => $user->id, 'ip' => $ip]);

        return $token;
    }

    /**
     * Complete a reset with the emailed token.
     *
     * @throws ValidationException When the token is unknown, already used or expired.
     */
    public function resetPassword(string $token, string $newPassword): User
    {
        $record = $this->resets->findRedeemable($this->hashToken($token));

        if ($record === null) {
            throw new ValidationException(
                [['field' => 'token', 'message' => 'This reset link is invalid or has expired. Please request a new one.']],
                'The password reset link is invalid or has expired.',
            );
        }

        $user = $this->users->findById((int) $record['user_id']);

        if ($user === null || !$user->isActive()) {
            throw new ValidationException(
                [['field' => 'token', 'message' => 'This reset link is no longer valid.']],
                'The password reset link is invalid or has expired.',
            );
        }

        $this->users->updatePasswordHash($user->id, $this->passwords->hash($newPassword));
        $this->resets->markUsed((int) $record['id']);

        // Anyone holding a stolen session loses it now.
        $revoked = $this->auth->revokeAllSessions($user->id);

        $this->logger->info('Password reset completed', ['user_id' => $user->id, 'sessions_revoked' => $revoked]);

        return $user;
    }

    /**
     * Change the password of an already-authenticated user.
     *
     * Returns a fresh token pair: every session was just revoked, including the
     * caller's, so it needs new credentials to keep working.
     *
     * @return array<string, mixed> The new token pair.
     *
     * @throws ValidationException When the current password is wrong.
     */
    public function changePassword(
        User $user,
        string $currentPassword,
        string $newPassword,
        ?string $userAgent,
        ?string $ip,
    ): array {
        if (!$this->passwords->verify($currentPassword, $user->passwordHash())) {
            $this->logger->notice('Change password failed: wrong current password', ['user_id' => $user->id]);

            throw new ValidationException(
                [['field' => 'current_password', 'message' => 'The current password is incorrect.']],
                'The current password is incorrect.',
            );
        }

        $this->users->updatePasswordHash($user->id, $this->passwords->hash($newPassword));
        $this->resets->invalidateAllForUser($user->id);

        $revoked = $this->auth->revokeAllSessions($user->id);

        $this->logger->info('Password changed', ['user_id' => $user->id, 'sessions_revoked' => $revoked]);

        return $this->auth->issueTokenPair($user, $userAgent, $ip);
    }

    private function isThrottled(int $userId): bool
    {
        if ($this->throttleSeconds <= 0) {
            return false;
        }

        $last = $this->resets->lastRequestedAt($userId);

        if ($last === null) {
            return false;
        }

        return (time() - (int) strtotime($last)) < $this->throttleSeconds;
    }

    private function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
