<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\UnauthorizedException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use RuntimeException;

/**
 * JWT issuing and verification.
 *
 * This is infrastructure only - no login/registration flow exists yet. The
 * authentication milestone will consume this service from an AuthService.
 */
final class TokenService
{
    public const TYPE_ACCESS  = 'access';
    public const TYPE_REFRESH = 'refresh';

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private readonly array $config)
    {
    }

    /**
     * @param array<string, mixed> $claims Additional public claims (e.g. ['sub' => 42]).
     */
    public function issueAccessToken(array $claims = []): string
    {
        return $this->issue($claims, self::TYPE_ACCESS, (int) $this->config['access_ttl']);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function issueRefreshToken(array $claims = []): string
    {
        return $this->issue($claims, self::TYPE_REFRESH, (int) $this->config['refresh_ttl']);
    }

    /**
     * Decode and verify a token.
     *
     * @return array<string, mixed> The token payload.
     *
     * @throws UnauthorizedException When the token is expired, tampered with or malformed.
     */
    public function decode(string $token, string $expectedType = self::TYPE_ACCESS): array
    {
        JWT::$leeway = (int) ($this->config['leeway'] ?? 0);

        try {
            $payload = (array) JWT::decode($token, new Key($this->secret(), (string) $this->config['algo']));
        } catch (ExpiredException) {
            throw new UnauthorizedException('The access token has expired.');
        } catch (SignatureInvalidException) {
            throw new UnauthorizedException('The access token signature is invalid.');
        } catch (\UnexpectedValueException | \DomainException) {
            throw new UnauthorizedException('The access token is malformed.');
        }

        if (($payload['iss'] ?? null) !== $this->config['issuer']) {
            throw new UnauthorizedException('The access token issuer is not recognised.');
        }

        // Issued for a different API that happens to share the secret - e.g.
        // a staging token replayed against production.
        if (!in_array($this->config['audience'], (array) ($payload['aud'] ?? []), true)) {
            throw new UnauthorizedException('The access token audience is not recognised.');
        }

        if (($payload['type'] ?? null) !== $expectedType) {
            throw new UnauthorizedException(sprintf('Expected a %s token.', $expectedType));
        }

        return $payload;
    }

    public function accessTokenTtl(): int
    {
        return (int) $this->config['access_ttl'];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function issue(array $claims, string $type, int $ttl): string
    {
        $issuedAt = time();

        $payload = array_merge($claims, [
            'iss'  => $this->config['issuer'],
            'aud'  => $this->config['audience'],
            'iat'  => $issuedAt,
            'nbf'  => $issuedAt,
            'exp'  => $issuedAt + $ttl,
            'jti'  => bin2hex(random_bytes(16)),
            'type' => $type,
        ]);

        return JWT::encode($payload, $this->secret(), (string) $this->config['algo']);
    }

    private function secret(): string
    {
        $secret = (string) ($this->config['secret'] ?? '');

        if ($secret === '' || $secret === 'change-me-to-a-64-char-random-string') {
            throw new RuntimeException('JWT_SECRET is not configured. Set a strong value in your .env file.');
        }

        return $secret;
    }
}
