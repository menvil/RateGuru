<?php

namespace Database\Factories;

use App\Enums\PushBrowser;
use App\Enums\PushPlatform;
use App\Models\PushSubscription;
use App\Support\Push\Base64Url;
use App\Support\Push\P256;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A Chrome-on-Android subscription at Google's push service, with a real
 * P-256 key, so a push can be encrypted for it.
 *
 * @extends Factory<PushSubscription>
 */
class PushSubscriptionFactory extends Factory
{
    public function definition(): array
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.Str::random(22).':'.Str::random(140);

        return [
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashOf($endpoint),
            'p256dh' => Base64Url::encode(P256::generate()['public_raw']),
            'auth' => Base64Url::encode(random_bytes(16)),
            'user_id' => null,
            'locale' => 'en',
            'timezone' => 'UTC',
            'platform' => PushPlatform::Android,
            'browser' => PushBrowser::Chrome,
            'installed_app' => false,
            'unopened_in_row' => 0,
            'last_seen_at' => now(),
        ];
    }

    /** At another push service, by its address. */
    public function at(string $endpoint): static
    {
        return $this->state(fn (): array => ['endpoint' => $endpoint, 'endpoint_hash' => PushSubscription::hashOf($endpoint)]);
    }
}
