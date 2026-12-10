<?php

namespace Database\Factories;

use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A test push due now.
 *
 * @extends Factory<PushDelivery>
 */
class PushDeliveryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'subscription_id' => PushSubscription::factory(),
            'kind' => PushKind::Test,
            'title' => 'Test notification',
            'body' => 'Notifications reach this device.',
            'url' => '/',
            'locale' => 'en',
            'status' => PushDeliveryStatus::Pending,
            'attempts' => 0,
            'due_at' => now(),
            'expires_at' => now()->addHours(4),
        ];
    }
}
