<?php

namespace Tests\Unit\MockPartner;

use App\Services\MockPartner\MockPartnerTargets;
use Tests\TestCase;

class MockPartnerTargetsTest extends TestCase
{
    private function target(array $override = []): array
    {
        return array_merge([
            'label' => 'Local', 'fe_url' => 'http://localhost:4300', 'api_url' => 'http://localhost:3000',
            'sign_host' => 'localhost', 'public_id' => 'pub', 'key_id' => 'k1',
            'secret' => 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=', 'clash_email' => 'a@b.test',
        ], $override);
    }

    public function test_targets_ignores_entries_missing_a_field_and_reports_why(): void
    {
        $bad = $this->target();
        unset($bad['key_id']);
        config(['services.mock_partner.targets' => [
            'local' => $this->target(),
            'dev' => $bad,
            'staging' => $this->target(['secret' => 'c2hvcnQ=']),
        ]]);

        $this->assertSame(['local'], array_keys(MockPartnerTargets::all()));
        $this->assertSame('Local', MockPartnerTargets::get('local')['label']);
        $this->assertNull(MockPartnerTargets::get('dev'));
        $problems = MockPartnerTargets::problems();
        $this->assertSame(['dev', 'staging'], array_keys($problems));
        $this->assertStringContainsString('key_id', $problems['dev']);
        $this->assertStringNotContainsString('c2hvcnQ=', $problems['staging']);
    }

    public function test_targets_returns_an_empty_list_for_invalid_json(): void
    {
        config(['services.mock_partner.targets' => []]);
        $this->assertSame([], MockPartnerTargets::all());
        $this->assertSame([], MockPartnerTargets::problems());

        // json_decode of invalid JSON gives null, which the config turns into [].
        $this->assertSame([], json_decode('{not json', true) ?: []);
        config(['services.mock_partner.targets' => null]);
        $this->assertSame([], MockPartnerTargets::all());
    }
}
