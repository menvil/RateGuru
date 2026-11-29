<?php

namespace App\Actions\Auth;

use App\Actions\Auth\Concerns\CreatesUserWithUniqueUsername;
use App\Actions\Users\GenerateUniqueUsernameAction;
use App\Exceptions\Auth\CannotGenerateUsernameException;
use App\Models\User;
use App\Support\Database\UniqueColumnViolation;
use App\Support\Locale\LocaleManager;
use Illuminate\Auth\Events\Registered;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class RegisterUserAction
{
    use CreatesUserWithUniqueUsername;

    public function __construct(
        private readonly GenerateUniqueUsernameAction $generateUniqueUsername,
        private readonly LocaleManager $locales,
    ) {}

    /**
     * The form is marked sensitive because it holds the plain password, and a
     * failure reported from under this call carries its arguments to the error
     * tracker.
     *
     * @param  array{name: string, email: string, password: string}  $validated
     */
    public function execute(#[SensitiveParameter] array $validated): User
    {
        // The hasher itself, not the facade: the facade's call would hold the
        // password in its arguments if hashing failed.
        $password = app(Hasher::class)->make($validated['password']);

        try {
            $user = $this->createUserWithUniqueUsername(
                $this->generateUniqueUsername,
                $validated['name'],
                fn (string $username): User => User::create([
                    'name' => $validated['name'],
                    'username' => $username,
                    'email' => $validated['email'],
                    // The language the person registered in, captured at the one
                    // moment we are certain of it. SetLocale has already resolved
                    // it for this request, so this is the site they were actually
                    // looking at — not a guess, and not the fallback.
                    //
                    // Without this the column stays NULL, preferredLocale() has
                    // nothing to prefer, and every later mail to this account
                    // falls back to whichever browser happens to be asking.
                    'locale' => $this->locales->enabledOrDefault(app()->getLocale()),
                    'password' => $password,
                    // The form refuses a sign-up without the box ticked (RegisterUserRequest).
                    'terms_accepted_at' => now(),
                ]),
            );
        } catch (CannotGenerateUsernameException $exception) {
            throw ValidationException::withMessages([
                'name' => __('auth.username_unavailable'),
            ]);
        } catch (QueryException $exception) {
            // The form checked the address before this write, but a second
            // registration with it — or the same form sent twice — can still
            // claim it first. That one is told the address is taken.
            if (! UniqueColumnViolation::on($exception, 'users', 'email')) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'email' => __('validation.unique', ['attribute' => __('validation.attributes.email')]),
            ]);
        }

        event(new Registered($user));
        Auth::login($user);

        return $user;
    }
}
