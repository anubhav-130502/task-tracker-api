<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Exceptions\TooManyRequestsException;
use App\Exceptions\UnauthorizedException;
use App\Exceptions\ValidationException;
use App\Models\User;
use App\Repositories\PermissionRepository;
use App\Repositories\RefreshTokenRepository;
use App\Repositories\UserRepository;
use DateTimeZone;
use Psr\Log\LoggerInterface;

/**
 * Login, logout and refresh-token rotation.
 *
 * Token model:
 *   - The access token is a short-lived, stateless JWT. It is never stored.
 *   - The refresh token is a long-lived JWT whose `jti` is recorded in the
 *     database alongside a SHA-256 hash of the token itself. That gives
 *     stateless verification plus the ability to revoke.
 *   - Every refresh ROTATES the token: the presented one is revoked and a new
 *     one is issued pointing back at it via parent_id.
 */
final class AuthService extends AbstractService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly RefreshTokenRepository $refreshTokens,
        private readonly TokenService $tokens,
        private readonly PasswordService $passwords,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterService $rateLimiter,
        private readonly PermissionRepository $permissions,
        private readonly int $loginMaxAttemptsPerAccount,
        private readonly int $loginMaxAttemptsPerIp,
        private readonly int $loginThrottleWindow,
        private readonly int $loginMaxAttemptsPerAccountGlobal = 50,
    ) {
    }

    /**
     * Which of the fixed capability catalog this user's role has been
     * granted - lets the frontend show/hide admin-adjacent UI (Settings tabs,
     * etc.) for a non-Admin role that's been given specific access, not just
     * for Admin itself. Always empty for Admin: it's never stored in
     * role_permissions (it has everything implicitly), and the frontend
     * checks the Admin role directly rather than relying on this list.
     *
     * @return list<string>
     */
    public function permissionsFor(User $user): array
    {
        return $this->permissions->keysForRole($user->roleId);
    }

    /**
     * @return array{user: User, tokens: array<string, mixed>}
     *
     * @throws UnauthorizedException     On unknown email or wrong password.
     * @throws ForbiddenException        On a suspended or not-yet-activated account.
     * @throws TooManyRequestsException  When the account or the caller's IP has failed too often recently.
     */
    public function login(string $email, string $password, ?string $userAgent, ?string $ip): array
    {
        $buckets = $this->loginBuckets($email, $ip);

        // Checked before the password is even looked at, so a locked-out
        // caller can't keep spending bcrypt cycles probing further. Checking
        // does not count as an attempt - only FAILURES are recorded (below):
        //
        //   account+IP  - guessing one account from one machine. Blocks only
        //                 that machine, so an attacker can no longer lock the
        //                 real user out of their own account from elsewhere.
        //   IP          - one machine trying many accounts.
        //   account     - a distributed attack on one account; a much higher
        //                 ceiling, so locking someone out takes many failures
        //                 from many IPs rather than five from anywhere.
        $window  = $this->loginThrottleWindow;
        $tooMany = $this->rateLimiter->isLimited($buckets['account_ip'], $this->loginMaxAttemptsPerAccount, $window)
            || $this->rateLimiter->isLimited($buckets['account'], $this->loginMaxAttemptsPerAccountGlobal, $window)
            || ($buckets['ip'] !== null && $this->rateLimiter->isLimited($buckets['ip'], $this->loginMaxAttemptsPerIp, $window));

        if ($tooMany) {
            $this->logger->warning('Login throttled', ['email' => $email, 'ip' => $ip]);

            throw new TooManyRequestsException('Too many login attempts. Please try again in a few minutes.');
        }

        $user = $this->users->findByEmail($email);

        if ($user === null) {
            // Burn equivalent CPU so "unknown account" and "wrong password"
            // take the same time and cannot be told apart.
            $this->passwords->verifyDummy($password);
            $this->recordFailedLogin($buckets);

            throw new UnauthorizedException('The email address or password is incorrect.');
        }

        if (!$this->passwords->verify($password, $user->passwordHash())) {
            $this->logger->notice('Failed login attempt', ['email' => $email, 'ip' => $ip]);
            $this->recordFailedLogin($buckets);

            throw new UnauthorizedException('The email address or password is incorrect.');
        }

        $this->assertUsable($user);

        // Opportunistically upgrade hashes created with an older work factor.
        if ($this->passwords->needsRehash($user->passwordHash())) {
            $this->users->updatePasswordHash($user->id, $this->passwords->hash($password));
        }

        $this->users->touchLastLogin($user->id);

        // A correct password resets THIS account's counters only. The IP
        // bucket is deliberately left alone: clearing it let an attacker reset
        // their own IP limit just by signing in to an account of their own
        // between guesses at other people's.
        $this->rateLimiter->clear($buckets['account_ip']);
        $this->rateLimiter->clear($buckets['account']);

        $this->logger->info('User logged in', ['user_id' => $user->id, 'ip' => $ip]);

        return [
            'user'   => $user,
            'tokens' => $this->issueTokenPair($user, $userAgent, $ip),
        ];
    }

    /**
     * Rotate a refresh token.
     *
     * @return array{user: User, tokens: array<string, mixed>}
     *
     * @throws UnauthorizedException
     */
    public function refresh(string $refreshToken, ?string $userAgent, ?string $ip): array
    {
        // Signature, expiry, issuer and token type are all checked here.
        $payload = $this->tokens->decode($refreshToken, TokenService::TYPE_REFRESH);

        $jti    = (string) ($payload['jti'] ?? '');
        $record = $jti === '' ? null : $this->refreshTokens->findByJti($jti);

        if ($record === null) {
            throw new UnauthorizedException('This refresh token is no longer recognised. Please sign in again.');
        }

        // REUSE DETECTION. A token that was already rotated should never be
        // presented again; if it is, either it was stolen or the chain was
        // replayed. Kill every session for that user and force a fresh login.
        if ($record['revoked_at'] !== null) {
            $ended = $this->refreshTokens->revokeAllForUser((int) $record['user_id']);

            $this->logger->warning('Refresh token reuse detected; all sessions revoked', [
                'user_id'          => (int) $record['user_id'],
                'jti'              => $jti,
                'sessions_revoked' => $ended,
                'ip'               => $ip,
            ]);

            throw new UnauthorizedException('This session has been revoked. Please sign in again.');
        }

        // Defence in depth: the jti matched, so confirm the token body does too.
        if (!hash_equals((string) $record['token_hash'], $this->hashToken($refreshToken))) {
            $this->refreshTokens->revokeAllForUser((int) $record['user_id']);

            $this->logger->warning('Refresh token hash mismatch; all sessions revoked', [
                'user_id' => (int) $record['user_id'],
                'jti'     => $jti,
            ]);

            throw new UnauthorizedException('This session has been revoked. Please sign in again.');
        }

        $user = $this->users->findById((int) $record['user_id']);

        if ($user === null) {
            throw new UnauthorizedException('The account for this session no longer exists.');
        }

        $this->assertUsable($user);

        // Rotate: retire the presented token, then chain the replacement to it.
        $this->refreshTokens->revoke((int) $record['id']);

        return [
            'user'   => $user,
            'tokens' => $this->issueTokenPair($user, $userAgent, $ip, (int) $record['id']),
        ];
    }

    /**
     * End one session, or all of them.
     *
     * Passing a refresh token revokes just that session. Omitting it revokes
     * every session the user has, which is the safer default for a client that
     * has lost track of its token.
     *
     * @return int Number of sessions ended.
     */
    public function logout(User $user, ?string $refreshToken): int
    {
        if ($refreshToken === null || trim($refreshToken) === '') {
            $ended = $this->refreshTokens->revokeAllForUser($user->id);

            $this->logger->info('User logged out of all sessions', ['user_id' => $user->id, 'sessions' => $ended]);

            return $ended;
        }

        try {
            $payload = $this->tokens->decode($refreshToken, TokenService::TYPE_REFRESH);
            $record  = $this->refreshTokens->findByJti((string) ($payload['jti'] ?? ''));
        } catch (UnauthorizedException) {
            // Logging out with an already-invalid token is not an error; the
            // caller's intent (end this session) is satisfied either way.
            return 0;
        }

        // Never let one user revoke another user's session.
        if ($record === null || (int) $record['user_id'] !== $user->id) {
            return 0;
        }

        $this->refreshTokens->revoke((int) $record['id']);

        $this->logger->info('User logged out', ['user_id' => $user->id]);

        return 1;
    }

    /**
     * Issue a fresh pair and record the refresh token. Used by login, refresh
     * and after a password change.
     *
     * @return array<string, mixed>
     */
    public function issueTokenPair(User $user, ?string $userAgent, ?string $ip, ?int $parentId = null): array
    {
        $accessToken = $this->tokens->issueAccessToken([
            'sub'   => $user->id,
            'uuid'  => $user->uuid,
            'email' => $user->email,
            'role'  => $user->role?->slug,
            // Read fresh, not from $user: changePassword() ends every session
            // (bumping the version) and then issues this pair with the User it
            // loaded BEFORE that - its version would already be out of date.
            'ver'   => $this->users->tokenVersion($user->id),
        ]);

        $refreshToken = $this->tokens->issueRefreshToken(['sub' => $user->id]);

        // Read back the jti the TokenService generated so it can be persisted.
        $refreshPayload = $this->tokens->decode($refreshToken, TokenService::TYPE_REFRESH);

        $this->refreshTokens->store(
            userId:    $user->id,
            jti:       (string) $refreshPayload['jti'],
            tokenHash: $this->hashToken($refreshToken),
            expiresAt: gmdate('Y-m-d H:i:s', (int) $refreshPayload['exp']),
            parentId:  $parentId,
            userAgent: $userAgent,
            ipAddress: $ip,
        );

        return [
            'token_type'         => 'Bearer',
            'access_token'       => $accessToken,
            'expires_in'         => $this->tokens->accessTokenTtl(),
            'refresh_token'      => $refreshToken,
            'refresh_expires_in' => (int) $refreshPayload['exp'] - time(),
        ];
    }

    /**
     * Revoke every session, e.g. after a password change or reset.
     */
    public function revokeAllSessions(int $userId): int
    {
        return $this->refreshTokens->revokeAllForUser($userId);
    }

    /**
     * Silently records the caller's own browser-detected IANA zone (e.g.
     * "Asia/Kolkata") - the one field of their own account a user may change
     * with no admin/manage permission at all. Every account otherwise sits
     * on the "UTC" default forever, since nothing else ever sets this.
     *
     * @throws ValidationException If the string isn't a real IANA identifier.
     */
    public function updateTimezone(User $actor, string $timezone): User
    {
        // ALL_WITH_BC, not the default ALL: plenty of real browsers/OSes still
        // report legacy backward-compatibility names (Asia/Calcutta rather
        // than Asia/Kolkata, US/Eastern rather than America/New_York, ...),
        // and DateTimeZone::ALL alone excludes exactly that "backward" alias
        // set - rejecting a name every PHP DateTimeZone still accepts and
        // resolves correctly just because it's not the modern preferred one.
        if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new ValidationException(
                [['field' => 'timezone', 'message' => 'That is not a recognised timezone.']],
                'The given data was invalid.',
            );
        }

        if ($timezone !== $actor->timezone) {
            $this->users->update($actor->id, ['timezone' => $timezone]);
        }

        return $this->users->findById($actor->id) ?? $actor;
    }

    /**
     * A token is only as good as the account behind it.
     *
     * @throws ForbiddenException
     */
    private function assertUsable(User $user): void
    {
        if ($user->isSuspended()) {
            throw new ForbiddenException('This account has been suspended. Please contact an administrator.');
        }

        if ($user->status === User::STATUS_INVITED) {
            throw new ForbiddenException('This account has not been activated yet.');
        }

        if (!$user->isActive()) {
            throw new ForbiddenException('This account is not active.');
        }
    }

    /**
     * The three rate-limit buckets one login attempt belongs to.
     *
     * @return array{account_ip: string, account: string, ip: ?string}
     */
    private function loginBuckets(string $email, ?string $ip): array
    {
        $account = strtolower(trim($email));

        // Hashed: rate_limits.bucket_key is VARCHAR(191) and an email alone
        // may be 255 chars (an over-long key would make login itself 500 in
        // strict mode) - and it keeps raw addresses out of that table.
        return [
            'account_ip' => 'login:account-ip:' . hash('sha256', $account . '|' . ($ip ?? 'unknown')),
            'account'    => 'login:account:' . hash('sha256', $account),
            'ip'         => $ip === null ? null : 'login:ip:' . $ip,
        ];
    }

    /** @param array{account_ip: string, account: string, ip: ?string} $buckets */
    private function recordFailedLogin(array $buckets): void
    {
        foreach ($buckets as $key) {
            if ($key !== null) {
                $this->rateLimiter->hit($key, $this->loginThrottleWindow);
            }
        }
    }

    private function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
