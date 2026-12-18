<?php

namespace App\Http\Controllers;

use App\Services\MockPartner\LoginLinkSigner;
use App\Services\MockPartner\MockPartnerTargets;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Mock Partner for AIExe SSO (Option B). The portal stores the tester's
 * choice in the session and sends the browser to AIExe /sso/start; AIExe
 * redirects back to handle() with `state`, which signs and sends login-link.
 *
 * Never log or render the secret, signature, state, code or loginUrl.
 */
class MockPartnerController extends Controller
{
    public const SWITCHES = ['bad_signature', 'stale_timestamp', 'reuse_request_id', 'use_changed_email'];

    private const PENDING_TTL_SECONDS = 300;

    private const START_AGAIN = 'Start again from the mock portal.';

    public function index(): View
    {
        return view('mock-partner.index', [
            'targets' => MockPartnerTargets::all(),
            'problems' => MockPartnerTargets::problems(),
            'users' => $this->users(),
            'switches' => self::SWITCHES,
            'handlerUrl' => url('/mock-partner/sso'),
        ]);
    }

    public function go(Request $request): RedirectResponse
    {
        $targets = MockPartnerTargets::all();
        abort_if($targets === [], 503, 'No AIExe environments are configured.');

        $data = $request->validate([
            'target' => ['required', 'string', Rule::in(array_keys($targets))],
            'user' => ['required', 'string', Rule::in(array_keys($this->users()))],
            'switches' => ['nullable', 'array'],
            'switches.*' => ['string', Rule::in(self::SWITCHES)],
        ]);

        $request->session()->put('mock_partner.pending', [
            'target' => $data['target'],
            'user' => $data['user'],
            'switches' => array_values(array_unique($data['switches'] ?? [])),
            'at' => now()->timestamp,
        ]);

        $target = $targets[$data['target']];

        return redirect()->away(rtrim($target['fe_url'], '/').'/sso/start?'.http_build_query(['partner' => $target['public_id']]));
    }

    public function handle(Request $request): View|RedirectResponse
    {
        abort_if(MockPartnerTargets::all() === [], 503, 'No AIExe environments are configured.');

        $pending = $request->session()->get('mock_partner.pending');
        $state = $request->query('state');

        if (! is_array($pending)
            || ! is_int($pending['at'] ?? null)
            || now()->timestamp - $pending['at'] > self::PENDING_TTL_SECONDS
            || ! is_string($state) || $state === '') {
            return $this->result(null, null, self::START_AGAIN);
        }

        $targetName = (string) ($pending['target'] ?? '');
        $userKey = (string) ($pending['user'] ?? '');
        $target = MockPartnerTargets::get($targetName);
        $user = $this->users()[$userKey] ?? null;
        if ($target === null || ! is_array($user)) {
            return $this->result(null, null, self::START_AGAIN);
        }
        $switches = is_array($pending['switches'] ?? null) ? $pending['switches'] : [];

        // One pending selection, used once.
        $request->session()->forget('mock_partner.pending');

        $body = json_encode($this->payload($state, $user, $userKey, $target, $switches), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $previousId = $request->session()->get('mock_partner.last_request_id');
        $requestId = in_array('reuse_request_id', $switches, true) && is_string($previousId) && $previousId !== ''
            ? $previousId
            : (string) Str::uuid();
        $request->session()->put('mock_partner.last_request_id', $requestId);

        $timestamp = now()->timestamp - (in_array('stale_timestamp', $switches, true) ? 120 : 0);

        $signature = LoginLinkSigner::sign(
            $target['secret'],
            strtolower($target['sign_host']),
            $target['key_id'],
            $timestamp,
            $requestId,
            $body,
        );
        if (in_array('bad_signature', $switches, true)) {
            $signature = $this->flipLastHexChar($signature);
        }

        try {
            $response = Http::withHeaders([
                'X-SSO-Key-Id' => $target['key_id'],
                'X-SSO-Timestamp' => (string) $timestamp,
                'X-SSO-Request-Id' => $requestId,
                'X-SSO-Signature' => $signature,
            ])
                ->withBody($body, 'application/json')
                ->timeout(10)
                ->withoutRedirecting()
                ->post(rtrim($target['api_url'], '/').LoginLinkSigner::PATH);
        } catch (ConnectionException) {
            $this->log($targetName, $userKey, null, null, null);

            return $this->result($target['label'], $userKey, 'No response from AIExe.');
        }

        $json = $this->json($response);
        $code = is_string($json['code'] ?? null) ? $json['code'] : null;
        $supportRef = is_string($json['supportRef'] ?? null) ? $json['supportRef'] : null;
        $this->log($targetName, $userKey, $response->status(), $code, $supportRef);

        if ($response->status() === 201) {
            $loginUrl = $json['loginUrl'] ?? null;
            if (is_string($loginUrl) && $this->sameOrigin($loginUrl, $target['fe_url'])) {
                return redirect()->away($loginUrl);
            }

            return $this->result($target['label'], $userKey, 'AIExe returned a loginUrl that is not on the AIExe origin; not following it.', 201);
        }

        return $this->result($target['label'], $userKey, 'AIExe refused the login-link request.', $response->status(), $code, $supportRef);
    }

    /** @return array<string, array> */
    private function users(): array
    {
        $users = config('mock_partner.users');

        return is_array($users) ? $users : [];
    }

    private function payload(string $state, array $user, string $userKey, array $target, array $switches): array
    {
        $email = $user['email'] ?? null;
        if ($email === null) {
            $email = $target['clash_email'];
        }
        if (in_array('use_changed_email', $switches, true) && isset($user['email_changed'])) {
            $email = $user['email_changed'];
        }

        $payload = [
            'state' => $state,
            'user' => [
                'id' => $user['id'],
                'email' => $email,
                'emailVerified' => true,
                'name' => $user['name'],
            ],
        ];

        $company = is_array($user['company'] ?? null)
            ? array_intersect_key($user['company'], array_flip(['id', 'name', 'registrationNumber']))
            : [];
        if ($company !== []) {
            $payload['company'] = $company;
        }

        return $payload;
    }

    private function flipLastHexChar(string $signature): string
    {
        $last = substr($signature, -1);

        return substr($signature, 0, -1).($last === '0' ? '1' : '0');
    }

    private function json(ClientResponse $response): array
    {
        $decoded = json_decode($response->body(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * True only when $url starts with the canonical origin of $feUrl followed
     * by "/". Rejects backslashes, whitespace, control characters and
     * userinfo, so a PHP-vs-browser parser difference (e.g.
     * "https://evil.test\@fe.aiexe.test/") cannot send the browser elsewhere.
     */
    private function sameOrigin(string $url, string $feUrl): bool
    {
        if (preg_match('/[\\\\\s\x00-\x1f\x7f]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $origin = $this->canonicalOrigin($feUrl);

        return $origin !== null && str_starts_with($url, $origin.'/');
    }

    /** `scheme://host[:port]`, lowercase, default port dropped. */
    private function canonicalOrigin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }

        return $scheme.'://'.strtolower($parts['host']).($port !== null ? ':'.$port : '');
    }

    private function log(string $target, string $user, ?int $status, ?string $code, ?string $supportRef): void
    {
        Log::info('mock-partner login-link', [
            'target' => $target,
            'user' => $user,
            'status' => $status,
            'code' => $code,
            'supportRef' => $supportRef,
        ]);
    }

    private function result(?string $targetLabel, ?string $userKey, string $message, ?int $status = null, ?string $code = null, ?string $supportRef = null): View
    {
        return view('mock-partner.result', compact('targetLabel', 'userKey', 'message', 'status', 'code', 'supportRef'));
    }
}
