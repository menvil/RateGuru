<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\NormalizesEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules;

final class ResetPasswordRequest extends FormRequest
{
    use NormalizesEmail;

    /**
     * Names a first password, in the link its letter carries and in the form
     * the link opens. It chooses the words alone.
     */
    public const string FIRST_FIELD = 'first';

    /** @return array<string, list<string|Rules\Password>> */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:2048'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255', 'confirmed', Rules\Password::defaults()],
            self::FIRST_FIELD => ['nullable', 'string', 'max:1'],
        ];
    }
}
