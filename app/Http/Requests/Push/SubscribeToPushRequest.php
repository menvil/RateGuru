<?php

namespace App\Http\Requests\Push;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A browser's subscription as the site's script sends it
 * (resources/js/push.js): PushSubscription.toJSON(), the browser's time
 * zone, whether it runs as an installed app, and the public key it
 * subscribed with. Only the shape is checked here; whether it is a usable
 * subscription at a known push service is PushSubscriptionInput's.
 */
final class SubscribeToPushRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'subscription' => ['required', 'array'],
            'subscription.endpoint' => ['required', 'string', 'max:2048'],
            'subscription.keys' => ['required', 'array'],
            'subscription.keys.p256dh' => ['required', 'string', 'max:100'],
            'subscription.keys.auth' => ['required', 'string', 'max:40'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'standalone' => ['boolean'],
            // Empty while there are no keys; the save then refuses, as notifications are off.
            'key' => ['nullable', 'string', 'max:100'],
        ];
    }
}
