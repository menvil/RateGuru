<?php

namespace App\Http\Requests\Push;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Which subscription a browser speaks for: its address and its auth secret,
 * both of which only that browser and the site know (resources/js/push.js).
 * With the browser's time zone and whether it runs as an installed app,
 * when it says it was seen.
 */
final class IdentifyPushSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'endpoint' => ['required', 'string', 'max:2048'],
            'auth' => ['required', 'string', 'max:40'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'standalone' => ['boolean'],
        ];
    }
}
