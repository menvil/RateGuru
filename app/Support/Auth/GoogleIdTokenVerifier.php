<?php

namespace App\Support\Auth;

use App\Enums\SocialProvider;
use App\Exceptions\Auth\SocialAuthenticationException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Two\User as SocialiteUser;
use SensitiveParameter;
use Throwable;

/**
 * Reads the ID token Google's own sign-in button hands the page — a JWT
 * Google signed — and says who it names, only once everything that makes it
 * ours to trust holds: Google's signature, by a key Google publishes now; an
 * issuer of Google's; this site's client as its audience and its authorized
 * party; not expired and not issued in the future; and the nonce this
 * session gave the page, so a token minted for another page or another
 * browser is refused. What it names is handed on as the profile a provider
 * round trip would have fetched, for SocialIdentityNormalizer to read the same
 * way — Google vouches for the address only where it runs the mailbox.
 *
 * Google's keys are fetched over HTTPS and kept as long as Google's own cache
 * header says, at most a day; a token signed by a key not among them fetches
 * them once more, for the keys Google rotated in — at most once a minute.
 */
final class GoogleIdTokenVerifier
{
    public const string KEYS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    /** The longest ID token Google issues is a couple of kilobytes. */
    public const int TOKEN_LIMIT = 4096;

    private const array ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    private const string CACHE_KEY = 'auth.google.signing_keys';

    /** Seconds a clock may be off between Google and this server. */
    private const int LEEWAY = 60;

    /**
     * @throws SocialAuthenticationException when the token is not one this site may trust
     */
    public function verify(#[SensitiveParameter] string $token, string $nonce): SocialiteUser
    {
        if ($token === '' || strlen($token) > self::TOKEN_LIMIT || $nonce === '') {
            throw $this->refused('malformed');
        }

        $claims = $this->decode($token);
        $clientId = (string) config('services.google.client_id');

        $failure = match (true) {
            ! in_array($claims['iss'] ?? null, self::ISSUERS, true) => 'issuer',
            $clientId === '' || ($claims['aud'] ?? null) !== $clientId => 'audience',
            isset($claims['azp']) && $claims['azp'] !== $clientId => 'authorized_party',
            ! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce']) => 'nonce',
            ! is_string($claims['sub'] ?? null) || trim($claims['sub']) === '' => 'subject',
            default => null,
        };

        if ($failure !== null) {
            throw $this->refused($failure);
        }

        return (new SocialiteUser)->setRaw($claims)->map([
            'id' => $claims['sub'],
            'name' => is_string($claims['name'] ?? null) ? $claims['name'] : null,
            'email' => is_string($claims['email'] ?? null) ? $claims['email'] : null,
            'nickname' => null,
            'avatar' => null,
        ]);
    }

    /**
     * The token's claims once its signature and its times check out: by the
     * keys kept, then — for a key not among them — by Google's keys fetched
     * afresh.
     *
     * @return array<string, mixed>
     */
    private function decode(#[SensitiveParameter] string $token): array
    {
        $previous = [JWT::$leeway, JWT::$timestamp];
        // The application's clock, which tests can move, not PHP's own.
        [JWT::$leeway, JWT::$timestamp] = [self::LEEWAY, now()->getTimestamp()];

        try {
            try {
                $claims = JWT::decode($token, JWK::parseKeySet($this->keys(fresh: false), 'RS256'));
            } catch (Throwable $first) {
                // A key Google rotated in since they were kept: fetched afresh, at most once a minute, whatever tokens arrive.
                if (! str_contains($first->getMessage(), '"kid" invalid') || ! Cache::add(self::CACHE_KEY.'.refetched', true, 60)) {
                    throw $first;
                }

                $claims = JWT::decode($token, JWK::parseKeySet($this->keys(fresh: true), 'RS256'));
            }
        } catch (SocialAuthenticationException $unavailable) {
            throw $unavailable;
        } catch (Throwable $invalid) {
            throw $this->refused('signature_or_time', $invalid::class);
        } finally {
            [JWT::$leeway, JWT::$timestamp] = $previous;
        }

        return json_decode((string) json_encode($claims), true) ?: [];
    }

    /**
     * Google's signing keys: the ones kept, or fetched — and kept for as long
     * as Google's cache header allows, from a minute to a day.
     *
     * @return array{keys: list<array<string, mixed>>}
     */
    private function keys(bool $fresh): array
    {
        if (! $fresh && is_array($kept = Cache::get(self::CACHE_KEY)) && isset($kept['keys'])) {
            return $kept;
        }

        try {
            $response = Http::connectTimeout(2)->timeout(4)->withoutRedirecting()->acceptJson()->get(self::KEYS_URL);
        } catch (ConnectionException) {
            throw SocialAuthenticationException::providerFailed(SocialProvider::Google);
        }

        $keys = $response->json();

        if (! $response->successful() || ! is_array($keys) || ! is_array($keys['keys'] ?? null) || $keys['keys'] === []) {
            Log::warning('auth.google.signing_keys_unavailable', ['http_status' => $response->status()]);

            throw SocialAuthenticationException::providerFailed(SocialProvider::Google);
        }

        preg_match('/max-age=(\d+)/', (string) $response->header('Cache-Control'), $age);
        Cache::put(self::CACHE_KEY, ['keys' => array_values($keys['keys'])], max(60, min(86400, (int) ($age[1] ?? 3600))));

        return ['keys' => array_values($keys['keys'])];
    }

    /** Why a token was refused goes to the log, never the token: the person is told only that Google's answer could not be used. */
    private function refused(string $reason, ?string $exception = null): SocialAuthenticationException
    {
        Log::info('auth.google.id_token_refused', array_filter(['reason' => $reason, 'exception' => $exception]));

        return SocialAuthenticationException::providerRejected(SocialProvider::Google);
    }
}
