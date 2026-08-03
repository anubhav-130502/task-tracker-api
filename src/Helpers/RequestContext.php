<?php

declare(strict_types=1);

namespace App\Helpers;

use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Pulls client metadata off a request for audit columns.
 */
final class RequestContext
{
    /**
     * Client IP address.
     *
     * Deliberately reads REMOTE_ADDR only. X-Forwarded-For is trivially spoofed
     * by the client, so honouring it without a configured list of trusted
     * proxies would let anyone forge the IP recorded against a password reset.
     * Add explicit proxy handling here when the app runs behind a load balancer.
     */
    public static function clientIp(Request $request): ?string
    {
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        if (!is_string($ip) || $ip === '') {
            return null;
        }

        return filter_var($ip, FILTER_VALIDATE_IP) === false ? null : $ip;
    }

    public static function userAgent(Request $request): ?string
    {
        $agent = $request->getHeaderLine('User-Agent');

        return $agent === '' ? null : $agent;
    }
}
