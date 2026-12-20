<?php

namespace App\Actions\Auth;

use App\Actions\Auth\Concerns\CreatesUserWithUniqueUsername;
use App\Actions\Users\GenerateUniqueUsernameAction;
use App\Data\Auth\SocialIdentity;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Locale\LocaleManager;
use Illuminate\Auth\Events\Registered;
use InvalidArgumentException;

/**
 * Creates the account behind a social identity nobody has seen before.
 *
 * The User and its SocialAccount land in one transaction, so a crash or a
 * lost race can never leave a person without their identity or an identity
 * without its person. Mirrors RegisterUserAction wherever the two overlap —
 * the same username generator, the same locale capture, the same Registered
 * event — and differs only where a social account genuinely is different:
 * there is no password, and the email may start out verified when the
 * provider is the authority for it.
 *
 * Does not sign the user in; the caller owns the session.
 */
final class RegisterSocialUserAction
{
    use CreatesUserWithUniqueUsername;

    public function __construct(
        private readonly GenerateUniqueUsernameAction $generateUniqueUsername,
        private readonly LocaleManager $locales,
    ) {}

    /** @param  string|null  $language  the language the person was reading as they signed up; the request's when null */
    public function execute(SocialIdentity $identity, ?string $language = null): User
    {
        if ($identity->email === null) {
            throw new InvalidArgumentException('A social account cannot be registered without an email address.');
        }

        $name = $identity->displayName();

        $user = $this->createUserWithUniqueUsername(
            $this->generateUniqueUsername,
            $name,
            function (string $username) use ($identity, $name, $language): User {
                $user = User::create([
                    'name' => $name,
                    'username' => $username,
                    'email' => $identity->email,
                    // The language the person signed up in — the same rule,
                    // for the same reason, as RegisterUserAction. A callback
                    // at a plain address names the one read as they set out.
                    'locale' => $this->locales->enabledOrDefault($language ?? app()->getLocale()),
                    // A social-only account has no password at all. Never a
                    // random placeholder: a credential nobody knows is still a
                    // credential, and password reset exists for the day the
                    // person wants one.
                    'password' => null,
                    // Continued beside the notice that doing so confirms 18 or older and accepts the terms and privacy policy.
                    'terms_accepted_at' => now(),
                ]);

                if ($identity->emailVerifiedByProvider) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                }

                SocialAccount::create([
                    'user_id' => $user->id,
                    'provider' => $identity->provider,
                    'provider_user_id' => $identity->providerUserId,
                    'provider_email' => $identity->email,
                    // Recorded as the fact it is, including when it is false.
                    // This row is created from an address the provider may not
                    // have confirmed — that is why email_verified_at above stays
                    // null — and a later claim by the real owner has to be able
                    // to tell that from a confirmed one.
                    // Non-null by the guard at the top of this method.
                    'provider_email_verified' => $identity->emailVerifiedByProvider,
                ]);

                return $user;
            },
        );

        event(new Registered($user));

        return $user;
    }
}
