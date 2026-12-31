<?php

namespace App\Http\Requests\Auth;

use App\Support\Auth\AuthSurfaceContext;
use App\Support\Auth\GoogleIdTokenVerifier;
use Illuminate\Foundation\Http\FormRequest;

/**
 * What Google's own sign-in button hands the page, posted on: the ID token
 * (`credential`) and the surface it was pressed on — the modal, a form set
 * into a page, or a standalone page — read as leniently as a provider link's
 * (SocialRedirectRequest), the return path vetted before it is followed.
 */
final class GoogleOneTapRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'credential' => ['required', 'string', 'max:'.GoogleIdTokenVerifier::TOKEN_LIMIT],
            AuthSurfaceContext::SURFACE_FIELD => ['sometimes', 'nullable'],
            AuthSurfaceContext::MODE_FIELD => ['sometimes', 'nullable'],
            AuthSurfaceContext::RETURN_FIELD => ['sometimes', 'nullable'],
        ];
    }
}
