<?php

namespace App\Actions\Contact;

use App\Actions\Auth\ScreenRegistrationAction;
use App\Enums\TurnstileOutcome;
use App\Support\AbuseGuards\RateLimitKey;
use App\Support\Auth\RegistrationFormStamp;
use App\Support\Auth\TurnstileVerifier;
use App\Support\Observability\SecurityLog;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

/**
 * Whether a person wrote the message to the administration: a field only a
 * script fills in, how long the form took, and last, so that a mistake
 * elsewhere does not spend its single-use token, Cloudflare Turnstile — the
 * checks a sign-up passes (ScreenRegistrationAction), without its limits on
 * accounts.
 *
 * Refused the same way whichever it was, which would otherwise tell a script
 * what to change; what was typed stays in the form. What was found goes to the
 * security log, without the name, the address or the message.
 */
final class ScreenContactMessageAction
{
    /** Where a refusal is shown on the form. */
    public const string ERROR_FIELD = 'contact';

    public const string EVENT = 'security.contact_message_screened';

    private const string THROTTLED_EVENT = 'security.contact_message_screening_throttled';

    private const int LOG_LINES_PER_MINUTE = 30;

    /** Messages from one network in an hour while Cloudflare cannot be asked. */
    private const int HOURLY_WITHOUT_CHALLENGE = 3;

    public function __construct(
        private readonly RegistrationFormStamp $stamp,
        private readonly TurnstileVerifier $turnstile,
        private readonly SecurityLog $log,
    ) {}

    /**
     * @param  array<string, mixed>  $form
     *
     * @throws ValidationException when a script sent it, as far as can be told
     */
    public function handle(#[SensitiveParameter] array $form, ?string $ip): void
    {
        $reason = $this->reason($form, $ip);

        if ($reason === null) {
            return;
        }

        $this->log->write('contact-screening-log', self::EVENT, self::THROTTLED_EVENT, self::LOG_LINES_PER_MINUTE, ['reason' => $reason]);

        throw ValidationException::withMessages([self::ERROR_FIELD => __('ui.contact.refused')]);
    }

    /** @param  array<string, mixed>  $form */
    private function reason(#[SensitiveParameter] array $form, ?string $ip): ?string
    {
        if (filled($form[ScreenRegistrationAction::HONEYPOT_FIELD] ?? null)) {
            return 'honeypot';
        }

        $age = $this->stamp->ageOf($form[RegistrationFormStamp::FIELD] ?? null);

        if ($age === null) {
            return 'no_form_stamp';
        }

        if ($age < (int) config('registration.minimum_fill_seconds')) {
            return 'filled_too_fast';
        }

        if (! $this->turnstile->isConfigured()) {
            return null;
        }

        return match ($this->turnstile->verify($form[TurnstileVerifier::FIELD] ?? null, request()->getHost(), TurnstileVerifier::CONTACT_ACTION)) {
            TurnstileOutcome::Passed => null,
            TurnstileOutcome::Rejected => 'challenge_failed',
            TurnstileOutcome::Unavailable => $this->reasonWithoutChallenge($ip),
        };
    }

    /** While Cloudflare cannot be asked nobody can be told apart: a few still get through, so a complaint does. */
    private function reasonWithoutChallenge(?string $ip): ?string
    {
        try {
            return RateLimiter::hit(RateLimitKey::networkAction('contact-without-challenge', $ip), 3600) > self::HOURLY_WITHOUT_CHALLENGE
                ? 'limit_without_challenge'
                : null;
        } catch (Throwable) {
            return 'limits_unavailable';
        }
    }
}
