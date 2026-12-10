<?php

namespace App\Http\Requests\Profile;

use App\Support\Engagement\EngagementDay;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** The time zone a signed-in member's browser names, as `Intl` gives it: `Europe/Berlin`. */
final class MemberTimezoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'timezone' => ['required', 'string', 'max:64', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! EngagementDay::looksLikeZone($value)) {
                    $fail('The :attribute is not a time zone.');
                }
            }],
        ];
    }
}
