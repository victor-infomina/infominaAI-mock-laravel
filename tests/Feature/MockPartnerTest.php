<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MockPartner\LoginLinkSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class MockPartnerTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    private const LOGIN_LINK = 'https://api.aiexe.test/api/partner/v1/sso/login-link';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mock_partner.targets' => [
            'dev' => [
                'label' => 'AIExe dev',
                'fe_url' => 'https://fe.aiexe.test',
                'api_url' => 'https://api.aiexe.test',
                'sign_host' => 'API.aiexe.test',
                'public_id' => 'mock-partner-pub',
                'key_id' => 'mock-key-01',
                'secret' => self::SECRET,
                'clash_email' => 'taken@aiexe.test',
            ],
        ]]);
        $this->admin = User::factory()->create();
        Carbon::setTestNow(Carbon::createFromTimestamp(1760000000));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pending(string $user = 'alice', array $switches = [], ?int $at = null): array
    {
        return ['mock_partner.pending' => [
            'target' => 'dev',
            'user' => $user,
            'switches' => $switches,
            'at' => $at ?? now()->timestamp,
        ]];
    }

    private function fakeCreated(string $loginUrl = 'https://fe.aiexe.test/sso/land?code=abc'): void
    {
        Http::fake([self::LOGIN_LINK => Http::response(['loginUrl' => $loginUrl, 'expiresIn' => 60], 201)]);
    }

    private function sentRequest(): Request
    {
        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);

        return $recorded[0][0];
    }

    public function test_requires_login_for_every_mock_partner_route(): void
    {
        Http::fake();
        $this->get('/mock-partner')->assertRedirect('/login');
        $this->post('/mock-partner/go', ['target' => 'dev', 'user' => 'alice'])->assertRedirect('/login');
        $this->get('/mock-partner/sso?state=s1')->assertRedirect('/login');
        Http::assertNothingSent();
    }

    public function test_index_lists_targets_users_switches_and_the_handler_url(): void
    {
        $this->actingAs($this->admin)->get('/mock-partner')
            ->assertOk()
            ->assertSee('AIExe dev')
            ->assertSee('alice')
            ->assertSee('yyc-twin')
            ->assertSee('bad_signature')
            ->assertSee('stale_timestamp')
            ->assertSee('reuse_request_id')
            ->assertSee('use_changed_email')
            ->assertSee('Go to AIExe')
            ->assertSee(url('/mock-partner/sso'));
    }

    public function test_index_shows_configuration_problems_and_actions_answer_503_without_targets(): void
    {
        config(['services.mock_partner.targets' => ['staging' => ['label' => 'S', 'secret' => 'c2hvcnQ=']]]);

        $this->actingAs($this->admin)->get('/mock-partner')
            ->assertOk()
            ->assertSee('No AIExe environments are configured.')
            ->assertSee('staging')
            ->assertDontSee('c2hvcnQ=');
        $this->actingAs($this->admin)->post('/mock-partner/go', ['target' => 'staging', 'user' => 'alice'])->assertStatus(503);
        $this->actingAs($this->admin)->get('/mock-partner/sso?state=s1')->assertStatus(503);
    }

    public function test_go_redirects_to_the_aiexe_start_link_and_stores_the_selection(): void
    {
        $this->actingAs($this->admin)->post('/mock-partner/go', [
            'target' => 'dev',
            'user' => 'mover',
            'switches' => ['use_changed_email', 'stale_timestamp'],
        ])
            ->assertRedirect('https://fe.aiexe.test/sso/start?partner=mock-partner-pub')
            ->assertSessionHas('mock_partner.pending', [
                'target' => 'dev',
                'user' => 'mover',
                'switches' => ['use_changed_email', 'stale_timestamp'],
                'at' => 1760000000,
            ]);
    }

    public function test_go_rejects_an_unknown_target_user_or_switch(): void
    {
        $this->actingAs($this->admin)->post('/mock-partner/go', ['target' => 'nope', 'user' => 'alice'])
            ->assertSessionHasErrors('target');
        $this->actingAs($this->admin)->post('/mock-partner/go', ['target' => 'dev', 'user' => 'mallory'])
            ->assertSessionHasErrors('user');
        $this->actingAs($this->admin)->post('/mock-partner/go', ['target' => 'dev', 'user' => 'alice', 'switches' => ['nope']])
            ->assertSessionHasErrors('switches.0');
        $this->assertNull(session('mock_partner.pending'));
    }

    public function test_uses_the_latest_selection(): void
    {
        $this->fakeCreated();
        $this->actingAs($this->admin)->post('/mock-partner/go', ['target' => 'dev', 'user' => 'alice']);
        $this->actingAs($this->admin)->post('/mock-partner/go', ['target' => 'dev', 'user' => 'bob']);

        $this->actingAs($this->admin)->get('/mock-partner/sso?state=s1')->assertRedirect();

        $body = json_decode($this->sentRequest()->body(), true);
        $this->assertSame('mock-bob', $body['user']['id']);
    }

    public function test_signs_the_exact_body_it_sends(): void
    {
        $this->fakeCreated();

        $this->actingAs($this->admin)->withSession($this->pending('alice'))
            ->get('/mock-partner/sso?state=st/ate+1')->assertRedirect();

        $request = $this->sentRequest();
        $this->assertSame(self::LOGIN_LINK, $request->url());
        $this->assertSame('POST', $request->method());
        $this->assertSame('application/json', $request->header('Content-Type')[0]);
        $this->assertSame('mock-key-01', $request->header('X-SSO-Key-Id')[0]);
        $this->assertSame('1760000000', $request->header('X-SSO-Timestamp')[0]);
        $requestId = $request->header('X-SSO-Request-Id')[0];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $requestId);

        $expected = LoginLinkSigner::sign(self::SECRET, 'api.aiexe.test', 'mock-key-01', 1760000000, $requestId, $request->body());
        $this->assertSame($expected, $request->header('X-SSO-Signature')[0]);

        $this->assertSame(
            '{"state":"st/ate 1","user":{"id":"mock-alice","email":"mock-alice@mock-partner.test","emailVerified":true,"name":"Alice Mock"},"company":{"name":"Alice Mock Sdn Bhd","registrationNumber":"000123456789"}}',
            $request->body(),
        );
        $this->assertNull(session('mock_partner.pending'));
        $this->assertSame($requestId, session('mock_partner.last_request_id'));
    }

    public function test_user_without_company_sends_no_company_and_clash_uses_the_target_clash_email(): void
    {
        $this->fakeCreated();

        $this->actingAs($this->admin)->withSession($this->pending('clash'))
            ->get('/mock-partner/sso?state=s1')->assertRedirect();

        $body = json_decode($this->sentRequest()->body(), true);
        $this->assertSame('taken@aiexe.test', $body['user']['email']);
        $this->assertArrayNotHasKey('company', $body);
    }

    public function test_redirects_to_the_login_url_on_201(): void
    {
        $this->fakeCreated('https://fe.aiexe.test/sso/land?code=abc');

        $this->actingAs($this->admin)->withSession($this->pending())
            ->get('/mock-partner/sso?state=s1')
            ->assertStatus(302)
            ->assertRedirect('https://fe.aiexe.test/sso/land?code=abc');
    }

    public function test_refuses_a_login_url_on_another_origin(): void
    {
        $refused = [
            'https://evil.test/sso/land?code=abc',
            'http://fe.aiexe.test/sso/land',
            'https://fe.aiexe.test:8443/sso/land',
            '/relative',
            'https://evil.test\\@fe.aiexe.test/x',
            'https://fe.aiexe.test@evil.test/x',
            "https://fe.aiexe.test/sso/land\t?code=abc",
            'https://fe.aiexe.test/sso land',
            'https://user:pass@fe.aiexe.test/x',
        ];
        // One fake for the whole loop: Http::fake stubs accumulate and the first match wins.
        $url = null;
        Http::fake(function () use (&$url) {
            return Http::response(['loginUrl' => $url, 'expiresIn' => 60], 201);
        });
        foreach ($refused as $url) {

            $response = $this->actingAs($this->admin)->withSession($this->pending())->get('/mock-partner/sso?state=s1');

            $response->assertOk()->assertSee('not on the AIExe origin')->assertDontSee($url, false);
        }
    }

    public function test_does_not_follow_a_redirect_from_aiexe(): void
    {
        Http::fake(fn () => Http::response('', 307, ['Location' => 'https://evil.test/sso/login-link']));

        $this->actingAs($this->admin)->withSession($this->pending())
            ->get('/mock-partner/sso?state=s1')
            ->assertOk()
            ->assertSee('307');

        $this->assertCount(1, Http::recorded());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'evil.test'));
    }

    public function test_shows_the_aiexe_error_code_and_reference(): void
    {
        Http::fake([self::LOGIN_LINK => Http::response([
            'code' => 'SSO_EMAIL_IN_USE', 'message' => 'Email already used', 'supportRef' => 'REF-12345',
        ], 409)]);

        $this->actingAs($this->admin)->withSession($this->pending('clash'))
            ->get('/mock-partner/sso?state=s1')
            ->assertOk()
            ->assertSee('409')
            ->assertSee('SSO_EMAIL_IN_USE')
            ->assertSee('REF-12345')
            ->assertSee('AIExe dev')
            ->assertSee('clash');
    }

    public function test_shows_a_readable_page_when_aiexe_is_unreachable_or_answers_non_json(): void
    {
        Http::fake([self::LOGIN_LINK => Http::response('<html>Bad gateway</html>', 502)]);
        $this->actingAs($this->admin)->withSession($this->pending())
            ->get('/mock-partner/sso?state=s1')->assertOk()->assertSee('502');

        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        $this->actingAs($this->admin)->withSession($this->pending())
            ->get('/mock-partner/sso?state=s1')->assertOk()->assertSee('No response from AIExe');
    }

    public function test_refuses_to_sign_without_a_pending_selection(): void
    {
        Http::fake();

        $this->actingAs($this->admin)->get('/mock-partner/sso?state=s1')
            ->assertOk()->assertSee('Start again from the mock portal.');
        $this->actingAs($this->admin)->withSession($this->pending('alice', [], now()->timestamp - 301))
            ->get('/mock-partner/sso?state=s1')
            ->assertOk()->assertSee('Start again from the mock portal.');
        $this->actingAs($this->admin)->withSession($this->pending())
            ->get('/mock-partner/sso')
            ->assertOk()->assertSee('Start again from the mock portal.');

        Http::assertNothingSent();
    }

    public function test_bad_signature_switch_changes_the_signature(): void
    {
        $this->fakeCreated();

        $this->actingAs($this->admin)->withSession($this->pending('alice', ['bad_signature']))
            ->get('/mock-partner/sso?state=s1');

        $request = $this->sentRequest();
        $good = LoginLinkSigner::sign(self::SECRET, 'api.aiexe.test', 'mock-key-01', 1760000000, $request->header('X-SSO-Request-Id')[0], $request->body());
        $sent = $request->header('X-SSO-Signature')[0];
        $this->assertNotSame($good, $sent);
        $this->assertSame(strlen($good), strlen($sent));
        $this->assertMatchesRegularExpression('/^v1=[0-9a-f]{64}$/', $sent);
        $this->assertSame(1, count(array_diff_assoc(str_split($good), str_split($sent))));
    }

    public function test_stale_timestamp_switch_sends_now_minus_120(): void
    {
        $this->fakeCreated();

        $this->actingAs($this->admin)->withSession($this->pending('alice', ['stale_timestamp']))
            ->get('/mock-partner/sso?state=s1');

        $request = $this->sentRequest();
        $this->assertSame('1759999880', $request->header('X-SSO-Timestamp')[0]);
        $this->assertSame(
            LoginLinkSigner::sign(self::SECRET, 'api.aiexe.test', 'mock-key-01', 1759999880, $request->header('X-SSO-Request-Id')[0], $request->body()),
            $request->header('X-SSO-Signature')[0],
        );
    }

    public function test_reuse_request_id_switch_resends_the_previous_id(): void
    {
        $this->fakeCreated();
        $previous = '0312f629-5ed3-4b58-95fc-35a0c2369c07';

        $this->actingAs($this->admin)
            ->withSession($this->pending('bob', ['reuse_request_id']) + ['mock_partner.last_request_id' => $previous])
            ->get('/mock-partner/sso?state=s1');

        $this->assertSame($previous, $this->sentRequest()->header('X-SSO-Request-Id')[0]);
    }

    public function test_mover_uses_the_changed_email_when_the_switch_is_on(): void
    {
        $this->fakeCreated();
        $this->actingAs($this->admin)->withSession($this->pending('mover', ['use_changed_email']))
            ->get('/mock-partner/sso?state=s1');
        $this->assertSame('mock-mover-2@mock-partner.test', json_decode($this->sentRequest()->body(), true)['user']['email']);

        $this->fakeCreated();
        $this->actingAs($this->admin)->withSession($this->pending('mover'))
            ->get('/mock-partner/sso?state=s2');
        $this->assertSame('mock-mover@mock-partner.test', json_decode(Http::recorded()[0][0]->body(), true)['user']['email']);
    }

    public function test_never_renders_or_logs_the_secret(): void
    {
        $spy = Log::spy();
        $signatures = [];
        $loginUrl = 'https://fe.aiexe.test/sso/land?code=secret-code-123';
        // One fake for the whole test: Http::fake stubs accumulate and the first match wins.
        $next = Http::response(['loginUrl' => $loginUrl, 'expiresIn' => 60], 201);
        Http::fake(function (Request $request) use (&$signatures, &$next) {
            $signatures[] = $request->header('X-SSO-Signature')[0];

            return $next;
        });

        $bodies = [];
        $bodies[] = $this->actingAs($this->admin)->get('/mock-partner')->getContent();
        $bodies[] = $this->actingAs($this->admin)->post('/mock-partner/go', ['target' => 'dev', 'user' => 'alice'])->getContent();
        $bodies[] = $this->actingAs($this->admin)->get('/mock-partner/sso?state=state-value-xyz')->getContent();

        $next = Http::response(['code' => 'SSO_BAD_SIGNATURE', 'supportRef' => 'REF-1'], 401);
        $bodies[] = $this->actingAs($this->admin)->withSession($this->pending('alice', ['bad_signature']))
            ->get('/mock-partner/sso?state=state-value-xyz')
            ->assertOk()->assertSee('SSO_BAD_SIGNATURE')->getContent();

        $this->assertNotEmpty($signatures);
        foreach ($bodies as $body) {
            $this->assertStringNotContainsString(self::SECRET, $body);
            foreach ($signatures as $signature) {
                $this->assertStringNotContainsString(substr($signature, 3), $body);
            }
        }

        $leaks = function (...$args) use ($signatures) {
            $text = json_encode($args);
            foreach (array_merge([self::SECRET, 'state-value-xyz', 'secret-code-123'], array_map(fn ($s) => substr($s, 3), $signatures)) as $needle) {
                if (str_contains($text, $needle) || str_contains(json_encode($text), $needle)) {
                    return true;
                }
            }

            return false;
        };
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log', 'write'] as $method) {
            $spy->shouldNotHaveReceived($method, $leaks);
        }
        $spy->shouldHaveReceived('info');
    }
}
