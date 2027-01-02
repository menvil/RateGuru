<?php

namespace App\Http\Requests\Profile;

use App\Enums\ThemePreference;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The theme a signed-in member turned the page to: `light`, `dark` or `system`. */
final class MemberThemeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['theme' => ['required', 'string', Rule::enum(ThemePreference::class)]];
    }

    public function theme(): ThemePreference
    {
        return ThemePreference::from((string) $this->safe()->string('theme'));
    }
}
