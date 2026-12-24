<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\ResetPasswordAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Support\Auth\SessionGeneration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class NewPasswordController extends Controller
{
    /**
     * Display the password reset view.
     */
    public function create(Request $request): Response
    {
        // The page's address carries the reset token and the address it was
        // mailed to: every request the page makes — its stylesheet, its
        // script, its form — would otherwise carry them along as the
        // Referer, into this server's access log and beyond.
        return response()
            ->view('auth.reset-password', ['request' => $request])
            ->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * Handle an incoming new password request.
     */
    public function store(ResetPasswordRequest $request, ResetPasswordAction $resetPassword): RedirectResponse
    {
        // What the password broker finds the account by, and nothing else: it looks for whatever it is given.
        /** @var array{token: string, email: string, password: string} $validated */
        $validated = $request->safe()->only(['token', 'email', 'password']);

        // Reached from the emailed link while signed in to the same account —
        // how an account created through Google or Facebook sets its first
        // password. A reset of some other address is not news about this
        // profile, so it takes the ordinary route.
        $user = $request->user();

        $status = $resetPassword->execute($validated, $user instanceof User ? $user : null);

        if ($user instanceof User && Str::lower((string) $user->email) === Str::lower(trim($validated['email']))) {
            // The reset ended every session of the account; the one that set
            // the password from its own mailbox carries on.
            SessionGeneration::remember($request->session(), $user);

            return redirect()->route('profile.edit')->with('status', 'password-set');
        }

        return redirect()->route('login')->with('status', filled($request->validated(ResetPasswordRequest::FIRST_FIELD))
            ? __('profile.password.set_done')
            : __($status));
    }
}
