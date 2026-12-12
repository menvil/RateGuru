<?php

namespace App\Http\Requests\Push;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What the service worker sends when the browser replaced its subscription
 * (public/sw.js): the old one's address and auth secret, and the new
 * PushSubscription.toJSON().
 */
final class RenewPushSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'old' => ['required', 'array'],
            'old.endpoint' => ['required', 'string', 'max:2048'],
            'old.auth' => ['required', 'string', 'max:40'],
            'subscription' => ['required', 'array'],
            'subscription.endpoint' => ['required', 'string', 'max:2048'],
            'subscription.keys' => ['required', 'array'],
            'subscription.keys.p256dh' => ['required', 'string', 'max:100'],
            'subscription.keys.auth' => ['required', 'string', 'max:40'],
        ];
    }
}
