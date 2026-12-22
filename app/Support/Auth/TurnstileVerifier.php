<?php

namespace App\Support\Auth;

use App\Enums\TurnstileOutcome;
use App\Exceptions\Auth\TurnstileMisconfiguredException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Asks Cloudflare whether a form's Turnstile token is good: a sign-up's, or a
 * message's to the administration. The token is single-use and proves the
 * challenge was solved for this site and this form, so both are compared with
 * what Cloudflare reports.
 */
final class TurnstileVerifier
{
    /** The form field the widget writes its token to. */
    public const string FIELD = 'cf-turnstile-response';

    /** The sign-up forms. */
    public const string ACTION = 'register';

    public const string CONTACT_ACTION = 'contact';

    private const string VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** The longest token Cloudflare issues. */
    private const int TOKEN_LIMIT = 2048;

    private const array SECRET_ERRORS = ['missing-input-secret', 'invalid-input-secret'];

    /** Without both keys there is no widget to solve, so nothing is asked of anyone. */
    public function isConfigured(): bool
    {
        return filled(config('services.turnstile.site_key')) && filled(config('services.turnstile.secret_key'));
    }

    public function verify(#[SensitiveParameter] mixed $token, string $hostname, string $action = self::ACTION): TurnstileOutcome
    {
        if (! is_string($token) || $token === '' || strlen($token) > self::TOKEN_LIMIT) {
            return TurnstileOutcome::Rejected;
        }

        try {
            // In the body, never the URL: request URLs reach the error reports.
            // Short, because a person is waiting on the form.
            $response = Http::asForm()
                ->connectTimeout(2)
                ->timeout(4)
                ->withoutRedirecting()
                ->post(self::VERIFY_URL, [
                    'secret' => (string) config('services.turnstile.secret_key'),
                    'response' => $token,
                ]);
        } catch (ConnectionException) {
            return TurnstileOutcome::Unavailable;
        }

        $body = $response->json();

        if ($response->serverError() || ! is_array($body)) {
            return TurnstileOutcome::Unavailable;
        }

        if (($body['success'] ?? false) === true) {
            return $this->isForThisForm($body, $hostname, $action)
                ? TurnstileOutcome::Passed
                : TurnstileOutcome::Rejected;
        }

        return $this->failure((array) ($body['error-codes'] ?? []));
    }

    /**
     * Cloudflare's testing keys always report example.com and no action, so
     * they pass anywhere but production, where a testing key must never open
     * the form. A real token has to name both.
     *
     * @param  array<array-key, mixed>  $body
     */
    private function isForThisForm(array $body, string $hostname, string $action): bool
    {
        if (($body['metadata']['result_with_testing_key'] ?? false) === true) {
            return ! app()->isProduction() && ($body['action'] ?? $action) === $action;
        }

        return ($body['action'] ?? null) === $action && ($body['hostname'] ?? null) === $hostname;
    }

    /** @param  array<array-key, mixed>  $errors */
    private function failure(array $errors): TurnstileOutcome
    {
        if (array_intersect(self::SECRET_ERRORS, $errors) !== []) {
            report(TurnstileMisconfiguredException::secretRefused());

            return TurnstileOutcome::Unavailable;
        }

        return in_array('internal-error', $errors, true)
            ? TurnstileOutcome::Unavailable
            : TurnstileOutcome::Rejected;
    }
}
