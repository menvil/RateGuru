<?php

namespace App\Actions\Push;

use App\Enums\GameAudience;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Models\PushCampaign;
use App\Models\PushDelivery;
use App\Models\PushMessage;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\User;
use App\Queries\Engagement\OvertakesQuery;
use App\Queries\Push\DailyPushFactsQuery;
use App\Queries\Push\DuelPushFactsQuery;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Push\DailyPushChooser;
use App\Support\Push\DailySlot;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * Queues each person's push for the day (docs/architecture/push.md, "The
 * daily push"). A person is an account, or else a browser, or else a device
 * that is neither; their slot is 19:00 in the time zone of their device seen
 * last. While the slot is open and none of their devices had a push that day
 * of theirs, nor one due in the last 18 hours, the first kind due for them in
 * the order of priority is queued once for each device that still wants it:
 * not turned off, not resting, not left unopened five times in a row.
 *
 * The facts are read for many people at once, a few queries a batch, and
 * only for people whose slot is open; the pushes are inserted together, and
 * a device's one push a day is the database's to keep (subscription and
 * local day unique), so a run that overlaps another queues nothing twice.
 */
final class PlanDailyPushesAction
{
    /** Hours between two pushes to one person, whatever their days say: someone who moves time zones gets no second one. */
    public const int GAP_HOURS = 18;

    /** People whose facts are read together. */
    private const int BATCH = 500;

    /** Pushes inserted in one statement: a batch's people on all their devices would pass the parameters a statement may bind. */
    private const int INSERT_ROWS = 1000;

    /** Days a rematch push's link resumes the lost attempt. */
    public const int REMATCH_LINK_DAYS = 7;

    /** How far back a batch reads the leaderboards' passes: each person's own window, from their yesterday, is narrower. */
    private const int OVERTAKEN_LOOKBACK_HOURS = 48;

    public function __construct(
        private readonly DailyPushFactsQuery $facts,
        private readonly DuelPushFactsQuery $duels,
        private readonly ProjectSettingsManager $settings,
        private readonly OvertakesQuery $overtakes,
    ) {}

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
        $admins = $settings->mode === PushMode::Test ? $this->administrators() : null;
        $hour = (string) config('push.send_at');
        $fallback = (string) config('push.default_timezone');

        $open = $this->facts->devices()
            ->filter(fn (PushSubscription $device): bool => $admins === null || in_array($device->user_id, $admins, true))
            ->groupBy(fn (PushSubscription $device): string => self::personKey($device))
            ->map(function (Collection $devices) use ($hour, $now, $fallback): array {
                /** @var PushSubscription $latest */
                $latest = $devices->sortByDesc(fn (PushSubscription $device): int => $device->last_seen_at->getTimestamp())->first();

                return ['devices' => $devices, 'slot' => DailySlot::at($latest->timezone, $hour, $now, $fallback)];
            })
            ->filter(fn (array $person): bool => $person['slot']->open);

        $campaigns = in_array(PushKind::NewDuel, $offered, true) ? $this->duels->running($now) : collect();
        $queued = 0;

        $votesWait = $this->settings->current()->guestVotes()->enabled;
        // Leaderboards are on the site only while Engagement is.
        $boardsOn = in_array(PushKind::Overtaken, $offered, true) && $this->settings->featureEnabled(EngagementOnSite::FLAG);

        foreach ($open->chunk(self::BATCH) as $batch) {
            $queued += $this->planBatch($batch, $offered, $messages, $campaigns, $votesWait, $boardsOn, $now);
        }

        return $queued;
    }

    /**
     * @param  Collection<string, array{devices: Collection<int, PushSubscription>, slot: DailySlot}>  $batch
     * @param  list<PushKind>  $offered
     * @param  Collection<string, PushMessage>  $messages
     * @param  Collection<int, PushCampaign>  $campaigns
     */
    private function planBatch(Collection $batch, array $offered, Collection $messages, Collection $campaigns, bool $votesWait, bool $boardsOn, CarbonImmutable $now): int
    {
        $deviceIds = $batch->flatMap(fn (array $person): Collection => $person['devices']->pluck('id'))->map(intval(...))->values()->all();
        $history = $this->facts->history($deviceIds, $now)->groupBy('subscription_id');
        $accountsSeen = $this->facts->accountsLastSeen($batch->keys()->filter(fn (string $key): bool => str_starts_with($key, 'u:'))->map(fn (string $key): int => (int) substr($key, 2))->values()->all());
        $allOwners = $batch->map(fn (array $person, string $key): array => self::owners($key, $person['devices']))->flatten()->unique()->values()->all();
        // Votes wait only while the site lets them: with guest votes switched off, none is told about.
        $waiting = $votesWait ? $this->facts->newestWaitingVotes($allOwners) : [];
        $campaignOwners = $this->duels->campaignOwners($campaigns, $allOwners);
        $keys = $batch->keys()->map(fn (int|string $key): string => (string) $key)->all();
        $guests = array_values(array_filter($keys, fn (string $key): bool => str_starts_with($key, 'b:')));
        // Read apart: a guest browser stands for every device in it, which a member sharing that browser must not inherit.
        $told = $this->duels->told($campaigns, [...$keys, ...$allOwners]);
        $toldGuests = $this->duels->told($campaigns, $guests, $guests);
        $rematches = in_array(PushKind::Rematch, $offered, true) ? $this->duels->rematches($allOwners, $now) : ['losses' => [], 'latest' => []];
        // Only members rank on the leaderboards: the passes of the batch's accounts, read at once.
        $memberIds = $batch->keys()->map(fn (int|string $key): string => (string) $key)->filter(fn (string $key): bool => str_starts_with($key, 'u:'))
            ->map(fn (string $key): int => (int) substr($key, 2))->values()->all();
        $overtakes = $boardsOn && $memberIds !== [] ? $this->overtakes->since($memberIds, $now->subHours(self::OVERTAKEN_LOOKBACK_HOURS)) : [];
        $stopAfter = (int) config('push.stop_after_unopened');
        $rows = [];

        foreach ($batch as $key => $person) {
            /** @var Collection<int, PushSubscription> $devices */
            $devices = $person['devices'];
            $slot = $person['slot'];
            /** @var Collection<int, PushDelivery> $sent */
            $sent = $devices->flatMap(fn (PushSubscription $device): Collection => $history->get($device->id, collect()));

            if ($sent->contains(fn (PushDelivery $push): bool => $push->local_day === $slot->localDay || $push->due_at->greaterThan($now->subHours(self::GAP_HOURS)))) {
                continue;
            }

            $wanting = fn (PushKind $kind): Collection => $devices->filter(fn (PushSubscription $device): bool => $device->wants($kind, $now) && $device->unopened_in_row < $stopAfter);
            $wanted = array_values(array_filter($offered, fn (PushKind $kind): bool => $wanting($kind)->isNotEmpty()));
            $lastSeen = self::lastSeen((string) $key, $devices, $accountsSeen);
            $ofKind = fn (PushKind $kind): Collection => $sent->filter(fn (PushDelivery $push): bool => $push->kind === $kind);
            $owners = self::owners((string) $key, $devices);
            $newestVote = collect($owners)->map(fn (string $owner): ?CarbonImmutable => $waiting[$owner] ?? null)->filter()->max();
            $comeBacks = $lastSeen === null ? collect() : $ofKind(PushKind::ComeBack)->filter(fn (PushDelivery $push): bool => $push->due_at->greaterThan($lastSeen));
            $subjects = $sent->pluck('subject')->filter()->flip();
            // A campaign is told once a person, whichever device it went to, one removed since too.
            $toldThem = collect(str_starts_with((string) $key, 'b:') ? array_keys($toldGuests[(string) $key] ?? []) : [])
                ->merge(collect([(string) $key, ...$owners])->flatMap(fn (string $who): array => array_keys($told[$who] ?? [])))->flip();
            $member = str_starts_with((string) $key, 'u:');
            $campaign = $campaigns->first(fn (PushCampaign $campaign): bool => ! $subjects->has($campaign->subject()) && ! $toldThem->has($campaign->subject())
                && in_array(($member ? GameAudience::Authenticated : GameAudience::Anonymous)->value, $campaign->reaches, true)
                && self::mayTell($campaignOwners[(int) $campaign->id] ?? null, $owners));
            // A loss on the person's latest game of its kind, whichever of their browsers or account it was played under.
            $latest = [];

            foreach ($owners as $owner) {
                foreach ($rematches['latest'][$owner] ?? [] as $gameId => $attemptId) {
                    $latest[$gameId] = max($latest[$gameId] ?? 0, $attemptId);
                }
            }

            // A guest's loss goes only to the devices of the browser it was played in, where its link resumes it.
            $playedOn = fn (array $loss): Collection => $wanting(PushKind::Rematch)->filter(fn (PushSubscription $device): bool => $loss['browser'] === null || $device->visitor_hash === $loss['browser']);
            $rematch = collect($owners)->flatMap(fn (string $owner): array => $rematches['losses'][$owner] ?? [])
                ->filter(fn (array $loss): bool => ($latest[$loss['gameId']] ?? 0) === $loss['attemptId'] && ! $subjects->has($loss['subject']) && $loss['lostAt']->greaterThanOrEqualTo($slot->yesterdayStart) && $loss['lostAt']->lessThan($slot->dayStart)
                    && $playedOn($loss)->isNotEmpty())
                ->sortByDesc(fn (array $loss): int => $loss['lostAt']->getTimestamp())->first();

            // The latest pass since the start of their yesterday that they weren't told of — by whoever, on whichever board.
            // Counted from when the last one was planned, not when it went: a pass in the hour between is news the next evening.
            $lastOvertaken = $ofKind(PushKind::Overtaken)->max('created_at');
            $overtake = ! $member ? null : collect($overtakes[(int) substr((string) $key, 2)] ?? [])
                ->filter(fn (array $pass): bool => self::passedAt($pass)->greaterThanOrEqualTo($slot->yesterdayStart)
                    && ($lastOvertaken === null || self::passedAt($pass)->greaterThan($lastOvertaken))
                    && ! $subjects->has(self::overtakenSubject($pass)))
                ->sortByDesc(fn (array $pass): int => self::passedAt($pass)->getTimestamp())->first();

            $kind = DailyPushChooser::choose($wanted, [
                'overtaken' => $overtake !== null,
                'newDuel' => $campaign !== null,
                'rematch' => $rematch !== null,
                'newestWaitingVote' => $newestVote,
                'lastVotesWaiting' => $ofKind(PushKind::VotesWaiting)->max('due_at'),
                'lastSeen' => $lastSeen,
                'comeBacksSinceSeen' => self::evenings($comeBacks),
                'lastComeBack' => $comeBacks->max('due_at'),
            ], $now);

            if ($kind === null) {
                continue;
            }

            $message = $messages->get($kind->value);
            $due = $slot->dueAt($now);
            $about = match ($kind) {
                PushKind::Overtaken => $overtake === null ? null : [
                    'subject' => self::overtakenSubject($overtake),
                    'url' => route('boards.show', ['board' => $overtake['board_key']], false),
                    'board' => ['name' => (string) $overtake['name'], 'translations' => $overtake['name_translations']],
                    'rival' => (string) $overtake['by_name'] !== '' ? (string) $overtake['by_name'] : '@'.$overtake['by_username'],
                    'place' => (string) $overtake['place'],
                ],
                PushKind::NewDuel => $campaign === null ? null : ['subject' => $campaign->subject(), 'url' => '/games/'.$campaign->game->slug, 'game' => ['title' => (string) $campaign->game->title, 'translations' => $campaign->game->title_translations], 'rival' => $campaign->rival, 'score' => ''],
                PushKind::Rematch => $rematch === null ? null : [...$rematch, 'url' => URL::temporarySignedRoute('push.rematch', $now->addDays(self::REMATCH_LINK_DAYS), ['attempt' => $rematch['publicId']], absolute: false)],
                default => null,
            };

            foreach ($kind === PushKind::Rematch && $rematch !== null ? $playedOn($rematch) : $wanting($kind) as $device) {
                $fill = match (true) {
                    $about === null => [],
                    // The board's name in the device's language, as its page shows it.
                    $kind === PushKind::Overtaken => ['{rival}' => $about['rival'], '{board}' => TranslatableField::resolve($about['board']['translations'], $about['board']['name'], $device->locale), '{place}' => $about['place']],
                    default => ['{game}' => DuelPushFactsQuery::title($about['game'], $device->locale), '{rival}' => $about['rival'], '{score}' => $about['score']],
                };
                $rows[] = [
                    'subscription_id' => $device->id,
                    'person_key' => $key,
                    'local_day' => $slot->localDay,
                    'subject' => $about['subject'] ?? null,
                    'kind' => $kind->value,
                    'title' => mb_substr(strtr($message?->textIn('title', $device->locale) ?? '', $fill), 0, 120),
                    'body' => mb_substr(strtr($message?->textIn('body', $device->locale) ?? '', $fill), 0, 300),
                    'url' => $about['url'] ?? self::url($kind),
                    'locale' => $device->locale,
                    'status' => PushDeliveryStatus::Pending->value,
                    'attempts' => 0,
                    'due_at' => $due,
                    // Out of time with the evening, however late the slot was planned: never in the night.
                    'expires_at' => $slot->sendAt->addSeconds((int) config('push.ttl_seconds')),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows === []) {
            return 0;
        }

        // The batch's chunks go in together or not at all: a person's devices can fall into two, and one left out
        // while another went in would never be planned that evening, as the person's day is then taken. Tried again
        // when it meets a renewal's locks the other way round: both steps can simply run again.
        return DB::transaction(function () use ($rows): int {
            $queued = 0;

            foreach (array_chunk($rows, self::INSERT_ROWS) as $chunk) {
                // A day a device's push ended on before it was ever tried — cancelled, out of time or gone at the hour — is
                // free again: it reached no push service, so the one planned now takes its place. One that was tried keeps
                // its day, so a push the service refused or answered too late is never sent again that evening.
                PushDelivery::query()
                    ->whereIn('subscription_id', array_column($chunk, 'subscription_id'))
                    ->whereIn('local_day', array_values(array_unique(array_column($chunk, 'local_day'))))
                    ->whereNotIn('status', [PushDeliveryStatus::Pending->value, PushDeliveryStatus::Sending->value, PushDeliveryStatus::Sent->value])
                    ->where('attempts', 0)
                    ->update(['local_day' => null]);
                $queued += PushDelivery::query()->insertOrIgnore($chunk);
            }

            return $queued;
        }, 3);
    }

    /**
     * Whether a campaign may tell a person: they are in its audience — any
     * of their owners is, or it tells everyone — and none of them played its
     * version already.
     *
     * @param  array{may: array<string, true>|null, played: array<string, true>}|null  $facts
     * @param  list<string>  $owners
     */
    private static function mayTell(?array $facts, array $owners): bool
    {
        if ($facts === null) {
            return false;
        }

        $played = array_filter($owners, fn (string $owner): bool => isset($facts['played'][$owner]));
        $in = $facts['may'] === null || array_filter($owners, fn (string $owner): bool => isset($facts['may'][$owner])) !== [];

        return $played === [] && $in;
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
     * When the person was last on the site: on any of their devices, or — a
     * member — anywhere in their account.
     *
     * @param  Collection<int, PushSubscription>  $devices
     * @param  array<int, CarbonImmutable>  $accountsSeen
     */
    public static function lastSeen(string $key, Collection $devices, array $accountsSeen): ?CarbonImmutable
    {
        $seen = $devices->map(fn (PushSubscription $device): CarbonImmutable => $device->last_seen_at)->all();

        if (str_starts_with($key, 'u:') && isset($accountsSeen[(int) substr($key, 2)])) {
            $seen[] = $accountsSeen[(int) substr($key, 2)];
        }

        return collect($seen)->max();
    }

    /** @return list<int> the administrators the Test mode reaches */
    private function administrators(): array
    {
        return User::query()->whereIn('id', PushSubscription::query()->active()->whereNotNull('user_id')->select('user_id'))->get()
            ->filter(fn (User $user): bool => $user->can('manage-push-notifications'))
            ->map(fn (User $user): int => (int) $user->id)->values()->all();
    }

    /**
     * The evenings these pushes went on, each once however many of the
     * person's devices it went to. One evening's pushes are due within hours
     * of each other — to each device in one run, a retried one minutes later —
     * and two evenings' at least GAP_HOURS apart, so one due twelve hours or
     * more after the first of an evening starts the next. Counted by the time
     * due, not the day: one that gave up its day to a renewal has none, and
     * its time due, read in UTC, can fall on the next date.
     *
     * @param  Collection<int, PushDelivery>  $pushes
     */
    private static function evenings(Collection $pushes): int
    {
        $starts = [];

        foreach ($pushes->sortBy('due_at') as $push) {
            $last = end($starts);

            if ($last === false || $push->due_at->greaterThanOrEqualTo($last->addHours(12))) {
                $starts[] = $push->due_at;
            }
        }

        return count($starts);
    }

    /**
     * Whose votes and games are the person's: the account's own, and each of
     * its browsers'.
     *
     * @param  Collection<int, PushSubscription>  $devices
     * @return list<string>
     */
    public static function owners(string $key, Collection $devices): array
    {
        $owners = str_starts_with($key, 'u:') ? [$key] : [];

        foreach ($devices as $device) {
            if ($device->visitor_hash !== null) {
                $owners[] = 'b:'.$device->visitor_hash;
            }
        }

        return array_values(array_unique($owners));
    }

    /** @param  array<string, mixed>  $pass */
    private static function passedAt(array $pass): CarbonImmutable
    {
        return CarbonImmutable::make($pass['at']) ?? CarbonImmutable::createFromTimestamp(0);
    }

    /**
     * A pass is told once: by its board, its passer and its day, so a rival
     * who passes again another day is news again.
     *
     * @param  array<string, mixed>  $pass
     */
    private static function overtakenSubject(array $pass): string
    {
        return 'overtaken:'.$pass['board_id'].':'.$pass['by_user_id'].':'.self::passedAt($pass)->toDateString();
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
