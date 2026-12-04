<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\NormalizesEmail;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The email typed into the sign-in screen, asked about before anything else.
 * Addresses are kept in lower case, as a sign-up requires them, so the one
 * typed is lowered before it is checked.
 */
class EmailSignInRequest extends FormRequest
{
    use NormalizesEmail;

    /** Marks the email step's own form, so a refusal of it posted without a script comes back on that step. */
    public const STEP_FIELD = '_email_step';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }
}
