<?php

namespace App\Queries\Push;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Models\AppOpen;
use App\Models\PushAsk;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use Carbon\CarbonImmutable;

/**
 * Growth → Notifications, Stats (docs/architecture/push.md, "Statistics"):
 * who is subscribed, what became of the asking and install windows, what
 * became of each kind of push, and how much the installed app is used —
 * grouped counts, a handful of queries whatever the numbers. Read-only.
 */
final class PushStatsQuery implements RawSqlPersistenceBoundary
{
    /**
     * The active subscriptions: in all, of guests and of members, in the
     * installed app, by platform and by language.
     *
     * @return array{total: int, members: int, inApp: int, platforms: array<string, int>, locales: array<string, int>}
     */
    public function subscribers(): array
    {
        $platforms = [];
        $locales = [];

        foreach (PushSubscription::query()->active()->selectRaw('platform, count(*) as total')->groupBy('platform')->get() as $row) {
            $platforms[(string) $row->getRawOriginal('platform')] = (int) $row->getAttribute('total');
        }

        foreach (PushSubscription::query()->active()->selectRaw('locale, count(*) as total')->groupBy('locale')->get() as $row) {
            $locales[(string) $row->getRawOriginal('locale')] = (int) $row->getAttribute('total');
        }

        arsort($platforms);
        arsort($locales);

        return [
            'total' => array_sum($platforms),
            'members' => PushSubscription::query()->active()->whereNotNull('user_id')->count(),
            'inApp' => PushSubscription::query()->active()->where('installed_app', true)->count(),
            'platforms' => $platforms,
            'locales' => $locales,
        ];
    }

    /**
     * Each offer's steps since a moment: offer => moment => step => count.
     *
     * @return array<string, array<string, array<string, int>>>
     */
    public function asks(CarbonImmutable $since): array
    {
        $found = [];

        foreach (PushAsk::query()->where('occurred_at', '>=', $since)->selectRaw('offer, moment, step, count(*) as total')->groupBy('offer', 'moment', 'step')->get() as $row) {
            $found[(string) $row->getRawOriginal('offer')][(string) $row->getRawOriginal('moment')][(string) $row->getRawOriginal('step')] = (int) $row->getAttribute('total');
        }

        return $found;
    }

    /**
     * Each kind of push queued since a moment, tests aside: how many, by
     * how far they got.
     *
     * @return array<string, array{queued: int, waiting: int, sent: int, shown: int, opened: int, openedSent: int, dropped: int}>
     */
    public function pushes(CarbonImmutable $since): array
    {
        $found = [];
        $rows = PushDelivery::query()->whereIn('kind', array_map(fn (PushKind $kind): string => $kind->value, PushKind::messages()))->where('created_at', '>=', $since)
            ->selectRaw('kind, status, count(*) as total, count(shown_at) as shown, count(opened_at) as opened')
            ->groupBy('kind', 'status')
            ->get();

        foreach ($rows as $row) {
            $kind = (string) $row->getRawOriginal('kind');
            $status = PushDeliveryStatus::tryFrom((string) $row->getRawOriginal('status'));
            $total = (int) $row->getAttribute('total');
            $found[$kind] ??= ['queued' => 0, 'waiting' => 0, 'sent' => 0, 'shown' => 0, 'opened' => 0, 'openedSent' => 0, 'dropped' => 0];
            $found[$kind]['queued'] += $total;
            $found[$kind]['shown'] += (int) $row->getAttribute('shown');
            $found[$kind]['opened'] += (int) $row->getAttribute('opened');

            // The open rate's two sides from the same pushes: one opened before its sending was written back is not yet Sent.
            if ($status === PushDeliveryStatus::Sent) {
                $found[$kind]['openedSent'] += (int) $row->getAttribute('opened');
            }

            match ($status) {
                PushDeliveryStatus::Sent => $found[$kind]['sent'] += $total,
                PushDeliveryStatus::Pending, PushDeliveryStatus::Sending => $found[$kind]['waiting'] += $total,
                default => $found[$kind]['dropped'] += $total,
            };
        }

        return $found;
    }

    /**
     * The installed app's opens since a moment, by kind of device: the days a
     * person opened it, and the people. An open is kept by its day alone, so
     * the days counted are the ones after the moment's own: the last 7 days
     * are 7 days, as the asks and pushes beside them are.
     *
     * @return array<string, array{opens: int, people: int}>
     */
    public function appOpens(CarbonImmutable $since): array
    {
        $found = [];
        $rows = AppOpen::query()->where('day', '>', $since->toDateString())
            ->selectRaw('platform, count(*) as opens, count(distinct owner_key) as people')
            ->groupBy('platform')
            ->get();

        foreach ($rows as $row) {
            $found[(string) $row->getRawOriginal('platform')] = ['opens' => (int) $row->getAttribute('opens'), 'people' => (int) $row->getAttribute('people')];
        }

        return $found;
    }
}
