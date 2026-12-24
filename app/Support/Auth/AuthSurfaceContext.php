<?php

namespace App\Support\Auth;

use App\Enums\AuthModalMode;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Where an authentication attempt started, and therefore where it ends.
 *
 * The standalone pages (/login, /register, /forgot-password) behave exactly
 * as they always have. The modal marks its requests explicitly — surface,
 * mode and the page the person was on — and everything started there comes
 * back to that page: a success lands on it, a failure lands on it with the
 * modal open again. A form set into a page itself — the sign-up on a game's
 * result — marks itself embedded and comes back the same way, except that a
 * failed form post lands with the modal shut, the errors shown in the form
 * on the page. A provider round trip started there that fails still opens
 * the modal: only the modal shows those notices.
 *
 * This class only decides where responses go. It authenticates nobody,
 * links nothing and never looks at credentials; the actions it wraps are
 * untouched.
 */
final readonly class AuthSurfaceContext
{
    public const string SURFACE_FIELD = '_auth_surface';

    public const string MODE_FIELD = '_auth_mode';

    public const string RETURN_FIELD = '_auth_return_to';

    public const string MODAL = 'modal';

    public const string EMBEDDED = 'embedded';

    /**
     * Modal and embedded failures get their own error bag so the other forms
     * of the page (a contact form with its own `email` field) never render
     * an authentication error as theirs.
     */
    public const string ERROR_BAG = 'authModal';

    /** Flashed for one request to reopen the modal after a provider round trip. */
    public const string FLASH_KEY = 'auth_modal';

    /** Where a reset link has just been sent: flashed to the standalone page, and among what is flashed to the modal. */
    public const string RESET_LINK_SENT_TO = 'reset_link_sent_to';

    /** Beside it: whether that link was asked for again. */
    public const string RESET_LINK_SENT_AGAIN = 'reset_link_sent_again';

    /**
     * Beside it, when the link had already gone out within the last minute
     * and no other was sent: the minutes until another can be asked for.
     */
    public const string RESET_LINK_WAIT = 'reset_link_wait';

    /** Beside it: whether it is for the first password of an account that signs in with a provider. */
    public const string RESET_LINK_SETS_PASSWORD = 'reset_link_sets_password';

    /**
     * Marks a link asked for with "Set a password": the screen saying that it
     * was sent speaks of setting one, not of resetting it. Words only — the
     * link is the same.
     */
    public const string SET_FIELD = '_auth_set_password';

    /**
     * Marks a reset link asked for again from the screen saying it was sent:
     * one sent is told from the first.
     */
    public const string RESEND_FIELD = '_auth_resend';

    /** Carries the context across the redirect to Google or Facebook and back. */
    private const string SESSION_KEY = 'auth.surface_context';

    private function __construct(
        private bool $returnsToPage,
        private AuthModalMode $mode,
        private string $returnPath,
    ) {}

    public static function page(): self
    {
        return new self(false, AuthModalMode::Login, AuthReturnUrl::FALLBACK);
    }

    /**
     * @param  array<array-key, mixed>  $input  request input carrying the modal's marker fields, if any; a whole form, password included
     * @param  AuthModalMode|null  $mode  fixed by the endpoint for form posts; read from the input otherwise
     */
    public static function fromInput(#[SensitiveParameter] array $input, ?AuthModalMode $mode = null): self
    {
        if (! in_array($input[self::SURFACE_FIELD] ?? null, [self::MODAL, self::EMBEDDED], true)) {
            return self::page();
        }

        return new self(
            true,
            $mode ?? AuthModalMode::fromInput($input[self::MODE_FIELD] ?? null),
            AuthReturnUrl::resolve($input[self::RETURN_FIELD] ?? null),
        );
    }

    /**
     * The context remembered before the provider redirect. One-time: a
     * callback that is replayed, or one that belongs to a flow started on a
     * standalone page, finds nothing and behaves like a page.
     */
    public static function pull(Session $session): self
    {
        $stored = $session->pull(self::SESSION_KEY);

        return is_array($stored) ? self::fromInput($stored) : self::page();
    }

    /**
     * Keeps the context for the way back from the provider. A flow started
     * on a standalone page clears whatever an abandoned modal attempt left.
     */
    public function remember(Session $session): void
    {
        if (! $this->returnsToPage) {
            $session->forget(self::SESSION_KEY);

            return;
        }

        $session->put(self::SESSION_KEY, [
            self::SURFACE_FIELD => self::MODAL,
            self::MODE_FIELD => $this->mode->value,
            self::RETURN_FIELD => $this->returnPath,
        ]);
    }

    /**
     * The page the attempt comes back to, when it does; null for the
     * standalone pages.
     */
    public function returnPath(): ?string
    {
        return $this->returnsToPage ? $this->returnPath : null;
    }

    /**
     * Whether the attempt comes back to the page it started on: true for the
     * modal and for a form embedded in a page alike, false for the
     * standalone pages.
     */
    public function returnsToPage(): bool
    {
        return $this->returnsToPage;
    }

    /**
     * Runs an authentication step and sends any validation failure it
     * raises back to the surface the attempt came from.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     *
     * @throws ValidationException
     */
    public function guard(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (ValidationException $exception) {
            throw $this->decorate($exception);
        }
    }

    public function decorate(ValidationException $exception): ValidationException
    {
        return $this->returnsToPage
            ? $exception->errorBag(self::ERROR_BAG)->redirectTo($this->returnPath)
            : $exception;
    }

    /**
     * Works through Laravel's own intended URL rather than around it: the
     * page the modal was opened on simply becomes the intended destination.
     */
    public function redirectAfterLogin(string $default): RedirectResponse
    {
        if ($this->returnsToPage) {
            redirect()->setIntendedUrl($this->returnPath);
        }

        return redirect()->intended($default);
    }

    /**
     * Standalone registration has always gone straight to its default
     * destination, ignoring any intended URL, and still does.
     */
    public function redirectAfterRegistration(string $default): RedirectResponse
    {
        if (! $this->returnsToPage) {
            return redirect($default);
        }

        redirect()->setIntendedUrl($this->returnPath);

        return redirect()->intended($default);
    }

    /**
     * The reset link is on its way to this address. The surface it was asked
     * for on says so instead of asking for the email again
     * (x-auth.reset-link-sent); the modal comes back open to do it. A second
     * link asked for there is said to be one, or the screen would look as if
     * nothing had happened. One asked for within a minute of the last is not
     * sent ($wait, in minutes): the screen stands for the last one and says
     * when another can be asked for.
     *
     * The standalone sign-in page asks for the link too, for the email it
     * holds: the page of the reset link is the one that says it was sent.
     */
    public function redirectAfterPasswordResetLinkRequest(string $email, bool $again = false, ?int $wait = null, bool $setsPassword = false): RedirectResponse
    {
        $sent = [
            self::RESET_LINK_SENT_TO => $email,
            self::RESET_LINK_SENT_AGAIN => $again && $wait === null,
            self::RESET_LINK_WAIT => $wait,
            self::RESET_LINK_SETS_PASSWORD => $setsPassword,
        ];

        if (! $this->returnsToPage) {
            return redirect()->route('password.request')->with($sent);
        }

        return redirect($this->returnPath)->with(self::FLASH_KEY, ['mode' => AuthModalMode::ForgotPassword->value] + $sent);
    }

    /** An expected social sign-in failure, shown on the surface it started from. */
    public function redirectAfterSocialFailure(string $message): RedirectResponse
    {
        if (! $this->returnsToPage) {
            return redirect()->route('login')->withErrors(['social' => $message]);
        }

        return redirect($this->returnPath)
            ->withErrors(['social' => $message], self::ERROR_BAG)
            ->with(self::FLASH_KEY, ['mode' => $this->mode->value]);
    }

    /**
     * The identity's email belongs to an existing account: the person has to
     * sign in to it, so the modal always comes back in login mode.
     */
    public function redirectToPendingLink(string $message): RedirectResponse
    {
        if (! $this->returnsToPage) {
            return redirect()->route('login')->with('status', $message);
        }

        return redirect($this->returnPath)->with(self::FLASH_KEY, [
            'mode' => AuthModalMode::Login->value,
            'notice' => $message,
        ]);
    }
}
