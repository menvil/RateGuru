<?php

namespace App\Actions\Push;

use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Models\PushDelivery;
use App\Models\PushMessage;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Queries\Push\DailyPushFactsQuery;
use App\Support\Push\DailyPushChooser;
use App\Support\Push\DailySlot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Queues each person's push for the day (docs/architecture/push.md, "The
 * daily push"). A person is an account, or else a browser, or else a device
 * that is neither; their slot is 19:00 in their own time zone — the one of
 * their device seen last. While the slot is open and they had no push that
 * day of theirs, nor one in the last 18 hours, the first kind due for them
 * in the order of priority is queued once for each of their devices that
 * still wants it: not turned off, not resting, not left unopened five times
 * in a row. push:send sends it at the hour.
 */
final class PlanDailyPushesAction
{
    /** Hours between two pushes to one person, whatever their days say: someone who moves time zones gets no second one. */
    public const int GAP_HOURS = 18;

    public function __construct(private readonly DailyPushFactsQuery $facts) {}

    /** @return int the pushes queued */
    public function handle(CarbonImmutable $now): int
    {
        $settings = PushSetting::current();

        if ($settings->readablePrivateKey() === null || $settings->mode === PushMode::Off) {
            return 0;
        }

        $offered = $this->facts->enabledKinds();

        if ($offered === []) {
            return 0;
        }

        $messages = PushMessage::query()->whereIn('kind', array_map(fn (PushKind $kind): string => $kind->value, $offered))->get()
            ->keyBy(fn (PushMessage $message): string => $message->kind->value);
        $queued = 0;

        foreach ($this->people($settings->mode) as $key => $devices) {
            $queued += $this->plan((string) $key, $devices, $offered, $messages, $now);
        }

        return $queued;
    }

    /**
     * @param  Collection<int, PushSubscription>  $devices
     * @param  list<PushKind>  $offered
     * @param  Collection<string, PushMessage>  $messages
     */
    private function plan(string $key, Collection $devices, array $offered, Collection $messages, CarbonImmutable $now): int
    {
        /** @var PushSubscription $latest */
        $latest = $devices->sortByDesc(fn (PushSubscription $device): int => $device->last_seen_at->getTimestamp())->first();
        $slot = DailySlot::at($latest->timezone, (string) config('push.send_at'), $now, (string) config('push.default_timezone'));

        if (! $slot->open || $this->facts->sentLately($key, $slot->localDay, $now->subHours(self::GAP_HOURS))) {
            return 0;
        }

        $stopAfter = (int) config('push.stop_after_unopened');
        $wanting = fn (PushKind $kind): Collection => $devices->filter(fn (PushSubscription $device): bool => $device->wants($kind, $now) && $device->unopened_in_row < $stopAfter);
        $wanted = array_values(array_filter($offered, fn (PushKind $kind): bool => $wanting($kind)->isNotEmpty()));
        $lastSeen = $latest->last_seen_at;

        $kind = DailyPushChooser::choose($wanted, [
            'newestWaitingVote' => $this->facts->newestWaitingVote($this->owners($key, $devices)),
            'lastVotesWaiting' => $this->facts->lastOfKind($key, PushKind::VotesWaiting),
            'lastSeen' => $lastSeen,
            'comeBacksSinceSeen' => $this->facts->countOfKindSince($key, PushKind::ComeBack, $lastSeen),
        ], $now);

        if ($kind === null) {
            return 0;
        }

        $message = $messages->get($kind->value);
        $due = $slot->dueAt($now);

        return DB::transaction(function () use ($wanting, $kind, $message, $key, $slot, $due): int {
            $count = 0;

            foreach ($wanting($kind) as $device) {
                PushDelivery::query()->create([
                    'subscription_id' => $device->id,
                    'person_key' => $key,
                    'local_day' => $slot->localDay,
                    'kind' => $kind,
                    'title' => mb_substr($message?->textIn('title', $device->locale) ?? '', 0, 120),
                    'body' => mb_substr($message?->textIn('body', $device->locale) ?? '', 0, 300),
                    'url' => self::url($kind),
                    'locale' => $device->locale,
                    'status' => PushDeliveryStatus::Pending,
                    'due_at' => $due,
                    'expires_at' => $due->addSeconds((int) config('push.ttl_seconds')),
                ]);
                $count++;
            }

            return $count;
        });
    }

    /**
     * Every active subscription, grouped by the person it belongs to — in
     * the Test mode only administrators'.
     *
     * @return Collection<string, Collection<int, PushSubscription>>
     */
    private function people(PushMode $mode): Collection
    {
        return PushSubscription::query()->active()->with('user')->get()
            ->filter(fn (PushSubscription $device): bool => $mode === PushMode::On || ($device->user !== null && $device->user->can('manage-push-notifications')))
            ->toBase()
            ->groupBy(fn (PushSubscription $device): string => self::personKey($device));
    }

    public static function personKey(PushSubscription $device): string
    {
        return match (true) {
            $device->user_id !== null => 'u:'.$device->user_id,
            $device->visitor_hash !== null => 'b:'.$device->visitor_hash,
            default => 's:'.$device->id,
        };
    }

    /**
     * Whose waiting votes are the person's: the account's own, and each of its browsers'.
     *
     * @param  Collection<int, PushSubscription>  $devices
     * @return list<string>
     */
    private function owners(string $key, Collection $devices): array
    {
        $owners = str_starts_with($key, 'u:') ? [$key] : [];

        foreach ($devices as $device) {
            if ($device->visitor_hash !== null) {
                $owners[] = 'b:'.$device->visitor_hash;
            }
        }

        return array_values(array_unique($owners));
    }

    /** The site's own page a kind of push opens. */
    private static function url(PushKind $kind): string
    {
        return match ($kind) {
            PushKind::TopOfDay => '/?sort=top',
            default => '/',
        };
    }
}
