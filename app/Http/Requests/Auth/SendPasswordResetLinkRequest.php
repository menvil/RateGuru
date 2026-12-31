<?php

namespace App\Http\Requests\Auth;

use App\Enums\AuthModalMode;
use App\Http\Requests\Auth\Concerns\CarriesAuthSurface;
use App\Http\Requests\Auth\Concerns\NormalizesEmail;
use App\Support\Auth\AuthSurfaceContext;
use Illuminate\Foundation\Http\FormRequest;

final class SendPasswordResetLinkRequest extends FormRequest
{
    use CarriesAuthSurface;
    use NormalizesEmail;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            AuthSurfaceContext::RESEND_FIELD => ['sometimes', 'nullable', 'string'],
            AuthSurfaceContext::SET_FIELD => ['sometimes', 'nullable', 'string'],
            ...$this->authSurfaceRules(),
        ];
    }

    protected function authMode(): AuthModalMode
    {
        return AuthModalMode::ForgotPassword;
    }
}
