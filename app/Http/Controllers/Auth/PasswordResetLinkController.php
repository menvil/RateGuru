<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\SendPasswordResetLinkAction;
use App\Enums\AuthModalMode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SendPasswordResetLinkRequest;
use App\Support\Auth\AuthSurfaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Emails the link, and says so where it was asked for. The sign-in
     * dialog's own script (resources/js/password-link.js) gets the screen that
     * says it as JSON, and puts it into the dialog; without the script the
     * page comes back with that screen on it.
     */
    public function store(
        SendPasswordResetLinkRequest $request,
        SendPasswordResetLinkAction $sendResetLink,
    ): RedirectResponse|JsonResponse {
        /** @var array{email: string, _auth_resend?: string|null, _auth_set_password?: string|null} $validated */
        $validated = $request->validated();
        $surface = AuthSurfaceContext::fromInput($validated, AuthModalMode::ForgotPassword);

        $wait = $surface->guard(fn (): ?int => $sendResetLink->execute($validated['email']));

        $again = isset($validated[AuthSurfaceContext::RESEND_FIELD]);
        $setsPassword = isset($validated[AuthSurfaceContext::SET_FIELD]);

        if ($request->expectsJson()) {
            return response()->json([
                'email' => $validated['email'],
                'title' => $setsPassword ? __('profile.password.set_title') : __('auth.forgot_password.title'),
                'panel' => view('auth.password-link-sent', [
                    'email' => $validated['email'],
                    'again' => $again && $wait === null,
                    'wait' => $wait,
                    'setsPassword' => $setsPassword,
                    'returnTo' => $surface->returnPath(),
                ])->render(),
            ]);
        }

        return $surface->redirectAfterPasswordResetLinkRequest($validated['email'], $again, $wait, $setsPassword);
    }
}
