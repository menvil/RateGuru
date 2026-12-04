<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AuthModalMode;
use App\Enums\EmailSignInStep;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\EmailSignInRequest;
use App\Queries\Auth\EmailSignInQuery;
use App\Support\Auth\AuthSurfaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * The sign-in screen's first question: what to ask for after this email
 * (EmailSignInQuery). Answered as JSON to the screen's own script, which
 * then shows the password, the rest of a new account, or the provider.
 * Posted as a form — no script yet, or none at all — it goes back to the
 * page with the email and the form it needs named, as a failed submission
 * of that form would: the screen opens on that step. An account that signs
 * in with a provider gets the login, whose "Forgot your password?" sets one.
 */
class EmailSignInController extends Controller
{
    public function __invoke(EmailSignInRequest $request, EmailSignInQuery $query): JsonResponse|RedirectResponse
    {
        $email = (string) $request->validated('email');
        $found = $query->for($email);

        if (! $request->expectsJson()) {
            return back()->withInput([
                'email' => $email,
                AuthSurfaceContext::MODE_FIELD => ($found['step'] === EmailSignInStep::Register ? AuthModalMode::Register : AuthModalMode::Login)->value,
            ]);
        }

        return response()->json([
            'step' => $found['step']->value,
            'providers' => array_map(fn (array $linked): array => [
                'value' => $linked['provider']->value,
                'available' => $linked['available'],
            ], $found['providers']),
        ]);
    }
}
