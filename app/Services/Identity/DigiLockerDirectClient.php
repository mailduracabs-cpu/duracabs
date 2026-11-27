<?php
declare(strict_types=1);
namespace App\Services\Identity;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Partner Aadhaar verification directly with DigiLocker (Requester credentials from API Setu).
 *
 * Same public methods as SandboxIdentityClient, so PartnerAadhaarController works unchanged:
 *   initiate()  -> OAuth2 + PKCE authorisation URL on DigiLocker (session_id = random state)
 *   callback()  -> DigiLocker redirects back with ?code&state; the code is exchanged server-side
 *   status()    -> created | succeeded | failed | expired, read from server-side storage
 *   identity()  -> eAadhaar XML fetched server-side with the access token, parsed by AadhaarIdentityParser
 *
 * The browser never sees the client secret, PKCE verifier or access token.
 * DigiLocker has no separate test environment, so this provider is always "live".
 */
final class DigiLockerDirectClient
{
    private const TTL_MINUTES = 30;

    public function environment(): string
    {
        return 'live';
    }

    public function enabled(): bool
    {
        return (string) config('partner_identity.digilocker.client_id') !== ''
            && (string) config('partner_identity.digilocker.client_secret') !== '';
    }

    public function assertConfigured(): void
    {
        if (!$this->enabled()) {
            throw new IdentityProviderException('DigiLocker is not configured. Set DIGILOCKER_CLIENT_ID and DIGILOCKER_CLIENT_SECRET in Laravel .env, then run php artisan optimize:clear.');
        }
        $redirect = (string) config('partner_identity.digilocker.redirect_uri');
        if (!filter_var($redirect, FILTER_VALIDATE_URL) || parse_url($redirect, PHP_URL_SCHEME) !== 'https') {
            throw new IdentityProviderException('DIGILOCKER_REDIRECT_URI must be the public HTTPS callback URL registered with DigiLocker.');
        }
        $base = (string) config('partner_identity.digilocker.base_url');
        if (parse_url($base, PHP_URL_SCHEME) !== 'https' || !in_array(strtolower((string) parse_url($base, PHP_URL_HOST)), ['digilocker.meripehchaan.gov.in', 'api.digitallocker.gov.in', 'digilocker.gov.in'], true)) {
            throw new IdentityProviderException('DIGILOCKER_BASE_URL must be an official DigiLocker HTTPS host.');
        }
    }

    private function url(string $pathKey): string
    {
        return rtrim((string) config('partner_identity.digilocker.base_url'), '/').'/'.ltrim((string) config('partner_identity.digilocker.'.$pathKey), '/');
    }

    private function key(string $state): string
    {
        return 'digilocker-direct:'.hash('sha256', $state);
    }

    private function load(string $state): ?array
    {
        $raw = Cache::get($this->key($state));
        if (!is_string($raw)) return null;
        try { $data = json_decode(Crypt::decryptString($raw), true, 8, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { return null; }
        return is_array($data) ? $data : null;
    }

    private function save(string $state, array $data): void
    {
        Cache::put($this->key($state), Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)), now()->addMinutes(self::TTL_MINUTES));
    }

    public function initiate(): array
    {
        $this->assertConfigured();
        $state = Str::random(48);
        $verifier = Str::random(64); // RFC 7636: 43–128 unreserved characters
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $this->save($state, ['status' => 'created', 'verifier' => $verifier, 'created_at' => time()]);

        $query = array_filter([
            'response_type' => 'code',
            'client_id' => (string) config('partner_identity.digilocker.client_id'),
            'redirect_uri' => (string) config('partner_identity.digilocker.redirect_uri'),
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'dl_flow' => (string) config('partner_identity.digilocker.dl_flow'),
            'acr' => (string) config('partner_identity.digilocker.acr'),
        ], fn ($v) => $v !== '');

        return [
            'session_id' => $state,
            'authorization_url' => $this->url('authorize_path').'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986),
        ];
    }

    /**
     * Handles DigiLocker's redirect. Never trusts anything but a code it can exchange itself.
     * Returns true when the code was exchanged; false otherwise (unknown/expired state, denial, failure).
     */
    public function callback(string $state, ?string $code, ?string $error): bool
    {
        if ($state === '' || strlen($state) > 100) return false;
        $session = $this->load($state);
        if (!$session || ($session['status'] ?? '') !== 'created') return false;
        if (($error !== null && $error !== '') || $code === null || $code === '' || strlen($code) > 512) {
            $this->save($state, ['status' => 'failed']);
            return false;
        }
        try {
            $response = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(20)
                ->withOptions(['allow_redirects' => false])
                ->post($this->url('token_path'), [
                    'code' => $code,
                    'grant_type' => 'authorization_code',
                    'client_id' => (string) config('partner_identity.digilocker.client_id'),
                    'client_secret' => (string) config('partner_identity.digilocker.client_secret'),
                    'redirect_uri' => (string) config('partner_identity.digilocker.redirect_uri'),
                    'code_verifier' => (string) $session['verifier'],
                ]);
        } catch (ConnectionException) {
            // Keep the session open so a retry from DigiLocker can still complete.
            return false;
        }
        $token = $response->json('access_token');
        if (!$response->successful() || !is_string($token) || $token === '') {
            logger()->warning('DigiLocker token exchange failed', [
                'http_status' => $response->status(),
                'error' => substr((string) ($response->json('error') ?? ''), 0, 80),
                'error_description' => substr((string) ($response->json('error_description') ?? ''), 0, 200),
            ]);
            $this->save($state, ['status' => 'failed']);
            return false;
        }
        $hasAadhaar = strtoupper((string) $response->json('eaadhaar', '')) === 'Y';
        $this->save($state, [
            'status' => 'succeeded',
            'documents_consented' => $hasAadhaar ? ['aadhaar'] : [],
            'token' => $token,
        ]);
        return true;
    }

    public function status(string $id): array
    {
        $session = $this->load($id);
        if (!$session) return ['id' => $id, 'status' => 'expired'];
        return [
            'id' => $id,
            'status' => (string) ($session['status'] ?? 'expired'),
            'documents_consented' => (array) ($session['documents_consented'] ?? []),
        ];
    }

    public function identity(string $id, AadhaarIdentityParser $parser): array
    {
        $session = $this->load($id);
        $token = is_array($session) ? ($session['token'] ?? null) : null;
        if (!is_string($token) || $token === '') {
            throw new IdentityProviderException('The DigiLocker session has expired. Please start verification again.', 422);
        }
        try {
            $response = Http::withToken($token)->connectTimeout(5)->timeout(25)
                ->withOptions(['allow_redirects' => false])
                ->get($this->url('eaadhaar_path'));
        } catch (ConnectionException) {
            throw new IdentityProviderException('DigiLocker is temporarily unreachable. Please retry.');
        }
        if ($response->status() === 401 || $response->status() === 403) {
            Cache::forget($this->key($id));
            throw new IdentityProviderException('DigiLocker access expired. Please start verification again.', 422);
        }
        if (!$response->successful()) {
            logger()->warning('DigiLocker eAadhaar fetch failed', ['http_status' => $response->status()]);
            throw new IdentityProviderException('Aadhaar could not be fetched from DigiLocker. Make sure Aadhaar is linked in your DigiLocker and retry.', 422);
        }
        $xml = substr($response->body(), 0, 2 * 1024 * 1024 + 1);
        $identity = $parser->parse($xml);
        // One-time use: the access token is not kept after the identity is read.
        Cache::forget($this->key($id));
        return $identity;
    }
}
