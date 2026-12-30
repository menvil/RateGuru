<?php

namespace App\Http\Requests\Auth;

use App\Rules\ContainsNoNullCharacter;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ConfirmPasswordRequest extends FormRequest
{
    /** @return array<string, list<string|ValidationRule>> */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'max:255', new ContainsNoNullCharacter],
        ];
    }
}
