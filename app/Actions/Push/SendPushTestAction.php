<?php

namespace App\Actions\Push;

use App\Actions\Push\Concerns\LocksPushSettings;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Exceptions\Push\CannotManagePushException;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sends a test push to every device of the administrator who asks, at once
 * and whatever the mode: the way to see that the keys, the encryption and
 * the push services all work before anyone else gets a thing. A few a
 * minute at most.
 */
final class SendPushTestAction
{
    use LocksPushSettings;

    public const int PER_MINUTE = 5;

    public function __construct(private readonly SendQueuedPushesAction $send) {}

    /**
     * @return array<int, PushDeliveryStatus> where each device's push ended up, by delivery id
     *
     * @throws CannotManagePushException
     */
    public function handle(User $admin, string $path): array
    {
        $key = 'push-test:'.$admin->getKey();

        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            throw CannotManagePushException::because('That’s enough tests for a minute. Try again shortly.');
        }

        RateLimiter::hit($key, 60);

        $ids = DB::transaction(function () use ($admin, $path): array {
            $locked = $this->lockAdministrator($admin);

            if ($this->lockSettings()->readablePrivateKey() === null) {
                throw CannotManagePushException::because('There are no keys to sign with: create them first.');
            }

            $now = CarbonImmutable::now();

            return array_values(PushSubscription::query()->active()->where('user_id', $locked->id)->orderBy('id')->get()
                ->map(fn (PushSubscription $subscription): int => (int) PushDelivery::query()->create([
                    'subscription_id' => $subscription->id,
                    'kind' => PushKind::Test,
                    'title' => 'Test notification',
                    'body' => 'Notifications reach this device. Sent '.$now->format('H:i').' UTC.',
                    'url' => $path,
                    'locale' => 'en',
                    'status' => PushDeliveryStatus::Pending,
                    'due_at' => $now,
                    'expires_at' => $now->addMinutes(15),
                    'sent_by_user_id' => $locked->id,
                ])->id)->all());
        });

        if ($ids === []) {
            throw CannotManagePushException::because('None of your devices is subscribed. Subscribe this browser first.');
        }

        return $this->send->handle($ids) ?? [];
    }
}
