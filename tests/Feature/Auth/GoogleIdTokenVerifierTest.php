<?php

use App\Exceptions\Auth\SocialAuthenticationException;
use App\Support\Auth\GoogleIdTokenVerifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * The ID token Google's own sign-in button hands the page: trusted only when
 * Google signed it with a key it publishes, for this site's client, in time,
 * and with the nonce this session gave the page.
 */

beforeEach(function () {
    Cache::flush();
    $this->verifier = app(GoogleIdTokenVerifier::class);
});

it('reads who a good token names, as the profile a round trip would have fetched', function () {
    fakeGoogleSigningKeys();
    $user = $this->verifier->verify(googleIdToken('nonce-1'), 'nonce-1');

    expect($user->getId())->toBe('google-subject-1')
        ->and($user->getEmail())->toBe('tapper@gmail.com')
        ->and($user->getName())->toBe('Tap Per')
        ->and($user->getRaw()['email_verified'])->toBeTrue();
});

it('refuses a token not for this site, not from Google, out of time, for another page, or not Google’s signature', function (Closure $token, string $nonce) {
    fakeGoogleSigningKeys();

    expect(fn () => $this->verifier->verify($token(), $nonce))->toThrow(SocialAuthenticationException::class);
})->with([
    'another client' => [fn () => googleIdToken('n', ['aud' => 'someone-else']), 'n'],
    'another authorized party' => [fn () => googleIdToken('n', ['azp' => 'someone-else']), 'n'],
    'not Google' => [fn () => googleIdToken('n', ['iss' => 'https://evil.example']), 'n'],
    'expired' => [fn () => googleIdToken('n', ['exp' => now()->subMinutes(5)->getTimestamp()]), 'n'],
    'issued in the future' => [fn () => googleIdToken('n', ['iat' => now()->addMinutes(10)->getTimestamp()]), 'n'],
    'another page’s nonce' => [fn () => googleIdToken('n'), 'other'],
    'no nonce' => [fn () => googleIdToken('n', ['nonce' => null]), 'n'],
    'no nonce held' => [fn () => googleIdToken('n'), ''],
    'no subject' => [fn () => googleIdToken('n', ['sub' => null]), 'n'],
    'signed by a key Google never published' => [fn () => googleIdToken('n', kid: 'stranger'), 'n'],
    'tampered' => [fn () => googleIdToken('n').'x', 'n'],
    'not a token' => [fn () => 'not-a-jwt', 'n'],
    'too long' => [fn () => str_repeat('a', GoogleIdTokenVerifier::TOKEN_LIMIT + 1), 'n'],
]);

it('allows a minute of clock difference', function () {
    fakeGoogleSigningKeys();

    expect($this->verifier->verify(googleIdToken('n', ['iat' => now()->addSeconds(30)->getTimestamp()]), 'n')->getId())->toBe('google-subject-1');
});

it('keeps Google’s keys as long as Google says, and fetches them again once for a key rotated in since', function () {
    $fetches = 0;
    Http::fake([GoogleIdTokenVerifier::KEYS_URL => function () use (&$fetches) {
        $fetches++;
        $kids = $fetches === 1 ? ['test-key-1'] : ['test-key-1', 'rotated'];

        return Http::response(['keys' => array_map(fn (string $kid): array => googleSigningKey($kid)['jwk'], $kids)], 200, ['Cache-Control' => 'max-age=19000']);
    }]);

    $this->verifier->verify(googleIdToken('n'), 'n');
    $this->verifier->verify(googleIdToken('n'), 'n');

    expect($fetches)->toBe(1);

    // Google rotated a key in: the kept keys lack it, so they are fetched once more.
    expect($this->verifier->verify(googleIdToken('n', kid: 'rotated'), 'n')->getId())->toBe('google-subject-1')
        ->and($fetches)->toBe(2);

    // A key no fetch knows asks Google no more than once a minute, however many tokens name one.
    expect(fn () => $this->verifier->verify(googleIdToken('n', kid: 'stranger'), 'n'))->toThrow(SocialAuthenticationException::class)
        ->and(fn () => $this->verifier->verify(googleIdToken('n', kid: 'another-stranger'), 'n'))->toThrow(SocialAuthenticationException::class)
        ->and($fetches)->toBe(2);

    // A minute on, a key rotated in since is fetched again.
    $this->travel(61)->seconds();

    expect(fn () => $this->verifier->verify(googleIdToken('n', kid: 'stranger'), 'n'))->toThrow(SocialAuthenticationException::class)
        ->and($fetches)->toBe(3);
});

it('says Google could not be reached when its keys cannot be read', function (Closure $answer) {
    Http::fake([GoogleIdTokenVerifier::KEYS_URL => $answer]);

    expect(fn () => $this->verifier->verify(googleIdToken('n'), 'n'))->toThrow(SocialAuthenticationException::class);
})->with([
    'a server error' => [fn () => Http::response('down', 503)],
    'no keys' => [fn () => Http::response(['keys' => []])],
]);
