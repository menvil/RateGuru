<?php

namespace App\Queries\Push;

use App\Enums\GameDuelPhase;
use App\Enums\GameDuelStatus;
use App\Enums\GameFlowStepType;
use App\Enums\GameStatus;
use App\Enums\PushAudience;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\GameVersion;
use App\Models\PushCampaign;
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
 *   less anyone who already played its version.
 * - The rematches waiting: an owner's latest attempt of a live game whose
 *   last fight, lost lately, left the rival rematches.
 */
final class DuelPushFactsQuery
{
    /** How far back a loss can wait for its rematch push: the evening of the next day, whatever the zone. */
    public const int LOSS_HOURS = 54;

    /** @var array<int, GameVersionSnapshot|null> */
    private array $snapshots = [];

    /** @return Collection<int, PushCampaign> the campaigns running on live games, the newest first */
    public function running(CarbonImmutable $now): Collection
    {
        return PushCampaign::query()->running($now)
            ->whereHas('game', fn ($game) => $game->where('status', GameStatus::Live))
            ->with('game:id,slug,title,title_translations')
            ->orderByDesc('id')
            ->get();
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
        $lost = GameDuel::query()->where('status', GameDuelStatus::Lost)->whereIn('attempt_id', $attempts->pluck('id'))->distinct()->pluck('attempt_id')->map(intval(...))->flip();
        $facts = [];

        foreach ($campaigns as $campaign) {
            $inGame = $attempts->filter(fn (GameAttempt $attempt): bool => (int) $attempt->game_id === (int) $campaign->game_id);

            $facts[(int) $campaign->id] = [
                'may' => match ($campaign->audience) {
                    PushAudience::Everyone => null,
                    PushAudience::Played => self::ownerSet($inGame),
                    PushAudience::Lost => self::ownerSet($inGame->filter(fn (GameAttempt $attempt): bool => $lost->has((int) $attempt->id))),
                },
                'played' => self::ownerSet($inGame->filter(fn (GameAttempt $attempt): bool => (int) $attempt->version_id === (int) $campaign->version_id)),
            ];
        }

        return $facts;
    }

    /**
     * The rematches waiting for these owners: per owner, the losses whose
     * rival is still there to beat.
     *
     * @param  list<string>  $owners
     * @return array<string, list<array{subject: string, lostAt: CarbonImmutable, publicId: string, slug: string, game: array{title: string, translations: array<string, string>|null}, rival: string, score: string}>>
     */
    public function rematches(array $owners, CarbonImmutable $now): array
    {
        if ($owners === []) {
            return [];
        }

        $losses = GameDuel::query()->where('status', GameDuelStatus::Lost)->where('completed_at', '>', $now->subHours(self::LOSS_HOURS))
            ->whereHas('attempt', fn ($attempt) => $this->owned($attempt, $owners))
            ->with('attempt.game:id,slug,title,title_translations,status')
            ->get();

        if ($losses->isEmpty()) {
            return [];
        }

        $attempts = $losses->map(fn (GameDuel $loss): GameAttempt => $loss->attempt)->unique('id');
        $fights = GameDuel::query()->whereIn('attempt_id', $attempts->pluck('id'))->orderBy('id')->get()->groupBy('attempt_id');
        $latest = $this->ownedAttempts($owners, $attempts->pluck('game_id')->map(intval(...))->unique()->values()->all())
            ->groupBy(fn (GameAttempt $attempt): string => self::ownerOf($attempt).'|'.$attempt->game_id)
            ->map(fn (Collection $mine): int => (int) $mine->max('id'));
        $found = [];

        foreach ($losses as $loss) {
            $attempt = $loss->attempt;
            $owner = self::ownerOf($attempt);
            /** @var Collection<int, GameDuel> $theirs */
            $theirs = $fights->get($attempt->id, collect());

            if ($attempt->game->status !== GameStatus::Live || (int) $theirs->last()?->id !== (int) $loss->id || $latest->get($owner.'|'.$attempt->game_id) !== (int) $attempt->id) {
                continue;
            }

            $rival = $this->rivalLeft($attempt, $theirs);

            if ($rival === null) {
                continue;
            }

            $found[$owner][] = [
                'subject' => 'rematch:'.$attempt->id.':'.$loss->rung,
                'lostAt' => $loss->completed_at ?? $now,
                'publicId' => $attempt->public_id,
                'slug' => $attempt->game->slug,
                'game' => ['title' => (string) $attempt->game->title, 'translations' => $attempt->game->title_translations],
                'rival' => $rival,
                'score' => $loss->player_matches.' : '.$loss->target,
            ];
        }

        return $found;
    }

    /** A game's title in a language, falling back to its own. */
    public static function title(array $game, string $locale): string
    {
        return TranslatableField::resolve($game['translations'] ?? null, (string) $game['title'], $locale);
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
