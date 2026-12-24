<?php

namespace Tests\Unit\MockPartner;

use App\Services\MockPartner\LoginLinkSigner;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class LoginLinkSignerTest extends TestCase
{
    private const SECRET = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    public function test_matches_the_published_test_vector(): void
    {
        $body = '{"test":"AIExe"}';

        $this->assertSame(
            '8a0a051721a51e56d449073e6ed8809bc40c9e38591c7851811738ddee5f8cd3',
            LoginLinkSigner::bodyDigest($body),
        );
        $this->assertSame(
            'v1=1687417febd6601af7693e82630948e6ee340bcef14207f7bba7b7c98cccedb9',
            LoginLinkSigner::sign(self::SECRET, 'api.aiexe.example', 'abc-stage-01', 1760000000, '0312f629-5ed3-4b58-95fc-35a0c2369c07', $body),
        );
    }

    public function test_rejects_a_secret_that_is_not_32_bytes(): void
    {
        foreach (['not base64 !!', base64_encode('short'), ''] as $bad) {
            try {
                LoginLinkSigner::sign($bad, 'h', 'k', 1, 'r', '{}');
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                if ($bad !== '') {
                    $this->assertStringNotContainsString($bad, $e->getMessage());
                }
            }
        }
    }
}
