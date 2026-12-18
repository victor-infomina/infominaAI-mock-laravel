<?php

namespace App\Services\MockPartner;

use InvalidArgumentException;

/**
 * Signs AIExe SSO login-link requests the way a real Partner backend does.
 * Never log or echo the secret or the signature.
 */
final class LoginLinkSigner
{
    public const PATH = '/api/partner/v1/sso/login-link';

    public static function bodyDigest(string $body): string
    {
        return hash('sha256', $body);
    }

    /** Returns the X-SSO-Signature header value: `v1=<hex>`. */
    public static function sign(string $secretB64, string $host, string $keyId, int $timestamp, string $requestId, string $body): string
    {
        $key = base64_decode($secretB64, true);
        if ($key === false || strlen($key) !== 32) {
            throw new InvalidArgumentException('The signing secret must be base64 for exactly 32 bytes.');
        }

        $canonical = implode("\n", [
            'AIEXE-SSO-V1',
            'POST',
            $host,
            self::PATH,
            $keyId,
            (string) $timestamp,
            $requestId,
            self::bodyDigest($body),
        ]);

        return 'v1='.hash_hmac('sha256', $canonical, $key, false);
    }
}
