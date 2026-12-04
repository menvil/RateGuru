<?php

namespace App\Queries\Auth;

use App\Enums\EmailSignInStep;
use App\Enums\SocialProvider;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Auth\SocialProviderAvailability;

/**
 * What the sign-in screen asks for next, given an email: nothing matches —
 * the rest of a new account; an account with a password — that password; an
 * account made with Google or Facebook and no password — the providers it
 * signs in with, each said to be on or off right now. An account with neither
 * is asked for a password too: logging in fails as it always has, and the
 * reset link sets one.
 *
 * It says whether an address has an account, as a sign-up refusing a taken
 * address always has; the route limits how often it can be asked.
 */
final class EmailSignInQuery
{
    public function __construct(
        private readonly SocialProviderAvailability $availability,
    ) {}

    /** @return array{step: EmailSignInStep, providers: list<array{provider: SocialProvider, available: bool}>} */
    public function for(string $email): array
    {
        $user = User::query()->where('email', $email)->first(['id', 'password']);

        if ($user === null) {
            return ['step' => EmailSignInStep::Register, 'providers' => []];
        }

        $linked = ! $user->hasPassword()
            ? SocialAccount::query()->where('user_id', $user->id)->orderBy('id')->pluck('provider')->all()
            : [];

        if ($linked === []) {
            return ['step' => EmailSignInStep::Password, 'providers' => []];
        }

        $providers = [];

        foreach (SocialProvider::cases() as $provider) {
            if (in_array($provider, $linked, true)) {
                $providers[] = ['provider' => $provider, 'available' => $this->availability->isAvailable($provider)];
            }
        }

        return ['step' => EmailSignInStep::Provider, 'providers' => $providers];
    }
}
