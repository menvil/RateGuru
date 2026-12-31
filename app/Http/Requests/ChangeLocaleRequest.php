<?php

namespace App\Http\Requests;

use App\Support\Locale\LocaleManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

final class ChangeLocaleRequest extends FormRequest
{
    /** @return array<string, list<string|In>> */
    public function rules(): array
    {
        return [
            'locale' => ['required', 'string', Rule::in(app(LocaleManager::class)->enabledCodes())],
        ];
    }
}
