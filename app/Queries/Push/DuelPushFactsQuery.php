<?php

namespace App\Queries\Push;

use App\Enums\GameAudience;
use App\Enums\GameDuelPhase;
use App\Enums\GameDuelStatus;
use App\Enums\GameFlowStepType;
use App\Enums\GameStatus;
use App\Enums\PushAudience;
use App\Enums\PushDeliveryStatus;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\GameTrafficPeriod;
use App\Models\GameVersion;
use App\Models\PushCampaign;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Queries\Games\GameTrafficQuery;
use App\Support\Games\Duel\DuelLadderState;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Flow\GameFlowRunner;
use App\Support\Games\Play\GameVisitor;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the duel pushes decide by, for many people at once
 * (docs/architecture/push.md, "Duel pushes"). People are their owners in a
 * game's terms — `u:{user}` for an account's attempts, `b:{browser}` for a
 * guest's. Read-only.
 *
 * - The campaigns running, each with the owners it may tell: its audience,
 *   less anyone who already played its version or a later one, or fought
 *   its rival on its set — and only while its version is active and still
 *   holds all the traffic of the audiences it was made for.
 * - The rematches waiting: an attempt of a live game whose last fight, lost
 *   lately, left the rival rematches — with each owner's latest attempt of
 *   each game, so a person's newer game, under another owner, wins.
 */
final class DuelPushFactsQuery
{
    /** How far back a loss can wait for its rematch push: the evening of the next day, whatever the zone. */
    public const int LOSS_HOURS = 54;

    /** @var array<int, GameVersionSnapshot|null> */
    private array $snapshots = [];

    public function __construct(private readonly GameTrafficQuery $traffic) {}

    /**
     * The campaigns running on live games, the newest first, each with
     * `reaches` narrowed — in memory, never saved — to the audiences its
     * version still holds all the traffic of; none whose version lost them
     * all, or was archived.
     *
     * @return Collection<int, PushCampaign>
     */
    public function running(CarbonImmutable $now): Collection
    {
        return PushCampaign::query()->running($now)
            ->whereHas('game', fn ($game) => $game->where('status', GameStatus::Live))
            ->with(['game:id,slug,title,title_translations', 'version:id,number,status'])
            ->orderByDesc('id')
            ->get()
            ->each(fn (PushCampaign $campaign) => $campaign->reaches = $this->reachesNow($campaign))
            ->filter(fn (PushCampaign $campaign): bool => $campaign->reaches !== [])
            ->values();
    }

    /**
     * Whether a campaign still tells this audience: its game live, its
     * version active and still holding all the audience's traffic.
     */
    public function stillReaches(PushCampaign $campaign, GameAudience $audience): bool
    {
        return $campaign->game()->where('status', GameStatus::Live)->exists()
            && in_array($audience->value, $this->reachesNow($campaign), true);
    }

    /**
     * The audiences — guests, members — a version holds all the traffic of,
     * in their period and in every split a traffic source has of them: who
     * would be given it. Anyone else might be given another version.
     *
     * @return list<string>
     */
    public function audiencesHeldBy(int $gameId, int $versionId): array
    {
        $all = [$versionId => 100];

        return array_values(array_map(fn (GameAudience $audience): string => $audience->value, array_filter(
            GameAudience::cases(),
            fn (GameAudience $audience): bool => ($this->traffic->currentPeriod($gameId, $audience)?->shares() ?? []) === $all
                && $this->traffic->currentSplits($gameId, $audience)->every(fn (GameTrafficPeriod $split): bool => $split->shares() === $all),
        )));
    }

    /**
     * Per campaign, the owners it may tell — null for everyone — and those
     * it must not, who played its version.
     *
     * @param  Collection<int, PushCampaign>  $campaigns
     * @param  list<string>  $owners
     * @return array<int, array{may: array<string, true>|null, played: array<string, true>}>
     */
    public function campaignOwners(Collection $campaigns, array $owners): array
    {
        if ($campaigns->isEmpty()) {
            return [];
        }

        $attempts = $owners === [] ? collect() : $this->ownedAttempts($owners, $campaigns->pluck('game_id')->map(intval(...))->unique()->values()->all());
        $fights = GameDuel::query()->whereIn('attempt_id', $attempts->pluck('id'))->get(['attempt_id', 'status', 'persona_user_id', 'set_key']);
        $lost = $fights->where('status', GameDuelStatus::Lost)->pluck('attempt_id')->map(intval(...))->flip();
        $numbers = GameVersion::query()->whereKey($attempts->pluck('version_id')->unique()->values()->all())->pluck('number', 'id');
        $facts = [];

        foreach ($campaigns as $campaign) {
            $inGame = $attempts->filter(fn (GameAttempt $attempt): bool => (int) $attempt->game_id === (int) $campaign->game_id);
            $metRival = $fights->filter(fn (GameDuel $fight): bool => (int) $fight->persona_user_id === (int) $campaign->persona_user_id && $fight->set_key === $campaign->set_key)
                ->pluck('attempt_id')->map(intval(...))->flip();

            $facts[(int) $campaign->id] = [
                'may' => match ($campaign->audience) {
                    PushAudience::Everyone => null,
                    PushAudience::Played => self::ownerSet($inGame),
                    PushAudience::Lost => self::ownerSet($inGame->filter(fn (GameAttempt $attempt): bool => $lost->has((int) $attempt->id))),
                },
                'played' => self::ownerSet($inGame->filter(fn (GameAttempt $attempt): bool => (int) ($numbers[$attempt->version_id] ?? 0) >= (int) $campaign->version->number || $metRival->has((int) $attempt->id))),
            ];
        }

        return $facts;
    }

    /**
     * Per person — by their key or any of their owners — the campaigns
     * already told to them, on whichever device: one removed since still
     * counts, as a person hears of a campaign once. A member's are also
     * those told on any device of theirs, removed ones too, under whatever
     * key the push had then — a guest's browser before they signed in. A
     * guest browser's, given in `$browsers`, are also those told on any device
     * in it under whatever key — an account signed out of since; never through
     * a member's owners, so a browser two accounts share keeps them apart.
     * With `$besides`, only pushes that went out on another evening than
     * that push's own: its planning run's pushes to the person's devices,
     * which keep its person and its moment, are its evening.
     *
     * @param  Collection<int, PushCampaign>  $campaigns
     * @param  list<string>  $people  person keys and owners
     * @param  list<string>  $browsers  guest browsers' keys (`b:`), each standing for every device in it
     * @return array<string, array<string, true>>
     */
    public function told(Collection $campaigns, array $people, array $browsers = [], ?PushDelivery $besides = null): array
    {
        if ($campaigns->isEmpty() || $people === []) {
            return [];
        }

        $people = array_values(array_unique($people));
        $members = [];
        $inBrowsers = [];

        foreach ($people as $key) {
            if (str_starts_with($key, 'u:')) {
                $members[(int) substr($key, 2)] = true;
            }
        }

        foreach ($browsers as $key) {
            if (str_starts_with($key, 'b:')) {
                $inBrowsers[substr($key, 2)] = true;
            }
        }

        /** @var array<int, list<string>> $devices their devices, removed ones too, by id, with whose they are */
        $devices = [];

        if ($members !== [] || $inBrowsers !== []) {
            PushSubscription::query()
                ->where(fn (Builder $device) => $device->whereIn('user_id', array_keys($members))->orWhereIn('visitor_hash', array_map(strval(...), array_keys($inBrowsers))))
                ->get(['id', 'user_id', 'visitor_hash'])
                ->each(function (PushSubscription $device) use (&$devices, $members, $inBrowsers): void {
                    if ($device->user_id !== null && isset($members[(int) $device->user_id])) {
                        $devices[(int) $device->id][] = 'u:'.$device->user_id;
                    }

                    if ($device->visitor_hash !== null && isset($inBrowsers[$device->visitor_hash])) {
                        $devices[(int) $device->id][] = 'b:'.$device->visitor_hash;
                    }
                });
        }

        $told = [];

        PushDelivery::query()
            ->where(fn (Builder $push) => $push->whereIn('person_key', $people)
                ->when($devices !== [], fn (Builder $theirDevices) => $theirDevices->orWhereIn('subscription_id', array_keys($devices))))
            ->where('created_at', '>=', $campaigns->min('starts_at'))
            ->whereIn('subject', $campaigns->map(fn (PushCampaign $campaign): string => $campaign->subject())->values()->all())
            ->when(
                $besides === null,
                fn (Builder $queued) => $queued->whereIn('status', [PushDeliveryStatus::Pending->value, PushDeliveryStatus::Sending->value, PushDeliveryStatus::Sent->value]),
                fn (Builder $sent) => $sent->where('status', PushDeliveryStatus::Sent->value)
                    ->whereNot(fn (Builder $sameEvening) => $sameEvening->where('person_key', $besides?->person_key)->where('created_at', $besides?->created_at)),
            )
            ->get(['person_key', 'subscription_id', 'subject'])
            ->each(function (PushDelivery $push) use (&$told, $devices): void {
                foreach ([(string) $push->person_key, ...$devices[(int) $push->subscription_id] ?? []] as $who) {
                    $told[$who][(string) $push->subject] = true;
                }
            });

        return $told;
    }

    /**
     * The rematches waiting for these owners: per owner, the losses whose
     * rival is still there to beat; and per owner, the latest attempt of
     * each game, for the person to keep only a loss on their latest.
     *
     * @param  list<string>  $owners
     * @return array{losses: array<string, list<array{subject: string, attemptId: int, browser: string|null, gameId: int, lostAt: CarbonImmutable, publicId: string, slug: string, game: array{title: string, translations: array<string, string>|null}, rival: string, score: string}>>, latest: array<string, array<int, int>>}
     */
    public function rematches(array $owners, CarbonImmutable $now): array
    {
        if ($owners === []) {
            return ['losses' => [], 'latest' => []];
        }

        $losses = GameDuel::query()->where('status', GameDuelStatus::Lost)->where('completed_at', '>', $now->subHours(self::LOSS_HOURS))
            ->whereHas('attempt', fn ($attempt) => $this->owned($attempt, $owners))
            ->with('attempt.game:id,slug,title,title_translations,status')
            ->get();

        if ($losses->isEmpty()) {
            return ['losses' => [], 'latest' => []];
        }

        $attempts = $losses->map(fn (GameDuel $loss): GameAttempt => $loss->attempt)->unique('id');
        $fights = GameDuel::query()->whereIn('attempt_id', $attempts->pluck('id'))->orderBy('id')->get()->groupBy('attempt_id');
        $latest = [];

        foreach ($this->ownedAttempts($owners, $attempts->pluck('game_id')->map(intval(...))->unique()->values()->all()) as $mine) {
            $latest[self::ownerOf($mine)][(int) $mine->game_id] = max($latest[self::ownerOf($mine)][(int) $mine->game_id] ?? 0, (int) $mine->id);
        }

        $found = [];

        foreach ($losses as $loss) {
            $attempt = $loss->attempt;
            $owner = self::ownerOf($attempt);
            /** @var Collection<int, GameDuel> $theirs */
            $theirs = $fights->get($attempt->id, collect());

            if ($attempt->game->status !== GameStatus::Live || (int) $theirs->last()?->id !== (int) $loss->id) {
                continue;
            }

            $rival = $this->rivalLeft($attempt, $theirs);

            if ($rival === null) {
                continue;
            }

            $found[$owner][] = [
                // Each loss once: a rematch lost again is offered again while the rival has rematches left.
                'subject' => 'rematch:'.$loss->id,
                'attemptId' => (int) $attempt->id,
                // A guest's attempt is that browser's: only there does the link resume it.
                'browser' => $attempt->user_id === null ? $attempt->visitor_hash : null,
                'gameId' => (int) $attempt->game_id,
                'lostAt' => $loss->completed_at ?? $now,
                'publicId' => $attempt->public_id,
                'slug' => $attempt->game->slug,
                'game' => ['title' => (string) $attempt->game->title, 'translations' => $attempt->game->title_translations],
                'rival' => $rival,
                'score' => $loss->player_matches.' : '.$loss->target,
            ];
        }

        return ['losses' => $found, 'latest' => $latest];
    }

    /**
     * Whether any of these owners has, by now, played the campaign's version
     * or a later one, or fought its rival — told about it already.
     *
     * @param  list<string>  $owners
     */
    public function playedSince(PushCampaign $campaign, array $owners): bool
    {
        $played = $this->campaignOwners(collect([$campaign]), $owners)[(int) $campaign->id]['played'] ?? [];

        return array_intersect_key($played, array_flip($owners)) !== [];
    }

    /**
     * Whether a rematch is still on offer for an attempt: its game live, its
     * last fight lost, the rival left with rematches on a version not
     * archived. A newer attempt doesn't close it — the person tapped the
     * rematch.
     */
    public function rematchOpen(GameAttempt $attempt): bool
    {
        if ($attempt->game()->where('status', GameStatus::Live)->doesntExist()) {
            return false;
        }

        $fights = GameDuel::query()->where('attempt_id', $attempt->id)->orderBy('id')->get();

        return $fights->last()?->status === GameDuelStatus::Lost && $this->rivalLeft($attempt, $fights) !== null;
    }

    /**
     * Whether any of these owners started the game again after this attempt:
     * a rematch of the older one is no longer what they would play.
     *
     * @param  list<string>  $owners
     */
    public function startedAgain(array $owners, int $gameId, int $attemptId): bool
    {
        return $owners !== [] && GameAttempt::query()->where('game_id', $gameId)->where('id', '>', $attemptId)->where(fn ($attempt) => $this->owned($attempt, $owners))->exists();
    }

    /**
     * A game's title in a language, falling back to its own.
     *
     * @param  array{title: string, translations?: array<string, string>|null}  $game
     */
    public static function title(array $game, string $locale): string
    {
        return TranslatableField::resolve($game['translations'] ?? null, (string) $game['title'], $locale);
    }

    /** @return list<string> the audiences a campaign was made for that its version, still active, holds all the traffic of now */
    private function reachesNow(PushCampaign $campaign): array
    {
        if (! $campaign->version->isActive()) {
            return [];
        }

        return array_values(array_intersect($campaign->reaches, $this->audiencesHeldBy((int) $campaign->game_id, (int) $campaign->version_id)));
    }

    /**
     * The rival's name when the attempt still stands on the Duel after the
     * loss and the rival has rematches left; null otherwise.
     *
     * @param  Collection<int, GameDuel>  $fights
     */
    private function rivalLeft(GameAttempt $attempt, Collection $fights): ?string
    {
        $snapshot = $this->snapshot((int) $attempt->version_id);
        $step = $snapshot === null ? null : GameFlowRunner::ofType($snapshot->flowSteps(), GameFlowStepType::Duel);

        if ($snapshot?->duel === null || $step === null || ! $attempt->isCompleted() || $attempt->current_step_key !== $step->key) {
            return null;
        }

        $visitor = new GameVisitor($attempt->audience, $attempt->user_id, $attempt->visitor_hash);
        $state = DuelLadderState::ofAttempt($snapshot->duel, DuelStepSettings::of($step->settings), $fights, $attempt, $visitor);

        if ($state->phase !== GameDuelPhase::Lost || $state->rematchesLeft < 1 || $state->current === null) {
            return null;
        }

        // Named as the duel's screens name it.
        return '@'.($snapshot->duel->rungs[$state->current->rung]['name'] ?? '');
    }

    /** A version's frozen snapshot, read once a run; none for a retired version. */
    private function snapshot(int $versionId): ?GameVersionSnapshot
    {
        if (! array_key_exists($versionId, $this->snapshots)) {
            $version = GameVersion::query()->find($versionId);
            $this->snapshots[$versionId] = $version !== null && $version->isActive() ? $version->read() : null;
        }

        return $this->snapshots[$versionId];
    }

    /**
     * @param  list<string>  $owners
     * @param  list<int>  $gameIds
     * @return Collection<int, GameAttempt>
     */
    private function ownedAttempts(array $owners, array $gameIds): Collection
    {
        return GameAttempt::query()->whereIn('game_id', $gameIds)->where(fn ($attempt) => $this->owned($attempt, $owners))
            ->get(['id', 'game_id', 'version_id', 'user_id', 'visitor_hash']);
    }

    /**
     * @param  Builder<GameAttempt>  $query
     * @param  list<string>  $owners
     */
    private function owned($query, array $owners): void
    {
        $users = [];
        $browsers = [];

        foreach ($owners as $owner) {
            str_starts_with($owner, 'u:') ? $users[] = (int) substr($owner, 2) : $browsers[] = substr($owner, 2);
        }

        $query->where(fn ($mine) => $mine->whereIn('user_id', $users === [] ? [0] : $users)
            ->orWhere(fn ($guest) => $guest->whereNull('user_id')->whereIn('visitor_hash', $browsers === [] ? [''] : $browsers)));
    }

    private static function ownerOf(GameAttempt $attempt): string
    {
        return $attempt->user_id !== null ? 'u:'.$attempt->user_id : 'b:'.$attempt->visitor_hash;
    }

    /**
     * @param  Collection<int, GameAttempt>  $attempts
     * @return array<string, true>
     */
    private static function ownerSet(Collection $attempts): array
    {
        $set = [];

        foreach ($attempts as $attempt) {
            $set[self::ownerOf($attempt)] = true;
        }

        return $set;
    }
}
