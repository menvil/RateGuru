<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\EmailSignInRequest;
use App\Queries\Auth\EmailSignInQuery;
use Illuminate\Http\JsonResponse;

/**
 * The sign-in screen's first question: what to ask for after this email
 * (EmailSignInQuery). Answered as JSON to the screen's own script, which
 * then shows the password, the rest of a new account, or the provider.
 */
class EmailSignInController extends Controller
{
    public function __invoke(EmailSignInRequest $request, EmailSignInQuery $query): JsonResponse
    {
        $found = $query->for((string) $request->validated('email'));

        return response()->json([
            'step' => $found['step']->value,
            'providers' => array_map(fn (array $linked): array => [
                'value' => $linked['provider']->value,
                'available' => $linked['available'],
            ], $found['providers']),
        ]);
    }
}
