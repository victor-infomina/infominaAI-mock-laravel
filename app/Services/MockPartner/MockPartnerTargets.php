<?php

namespace App\Services\MockPartner;

/**
 * AIExe environments the mock Partner can talk to, from
 * config('services.mock_partner.targets') (env MOCK_PARTNER_TARGETS).
 * Problems name the target and the reason, never a secret.
 */
final class MockPartnerTargets
{
    public const FIELDS = ['label', 'fe_url', 'api_url', 'sign_host', 'public_id', 'key_id', 'secret', 'clash_email'];

    /** @return array<string, array> valid targets only */
    public static function all(): array
    {
        $valid = [];
        foreach (self::raw() as $name => $target) {
            if (self::problemFor($target) === null) {
                $valid[(string) $name] = $target;
            }
        }

        return $valid;
    }

    public static function get(string $name): ?array
    {
        return self::all()[$name] ?? null;
    }

    /** @return array<string, string> target name => reason */
    public static function problems(): array
    {
        $problems = [];
        foreach (self::raw() as $name => $target) {
            $reason = self::problemFor($target);
            if ($reason !== null) {
                $problems[(string) $name] = $reason;
            }
        }

        return $problems;
    }

    /** @return array<string|int, mixed> */
    private static function raw(): array
    {
        $targets = config('services.mock_partner.targets');

        return is_array($targets) ? $targets : [];
    }

    private static function problemFor(mixed $target): ?string
    {
        if (! is_array($target)) {
            return 'target is not an object';
        }
        $missing = array_values(array_filter(
            self::FIELDS,
            fn (string $f) => ! isset($target[$f]) || ! is_string($target[$f]) || trim($target[$f]) === '',
        ));
        if ($missing !== []) {
            return 'missing '.implode(', ', $missing);
        }
        $key = base64_decode($target['secret'], true);
        if ($key === false || strlen($key) !== 32) {
            return 'secret is not base64 for 32 bytes';
        }

        return null;
    }
}
