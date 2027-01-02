<?php

namespace App\Actions\Games;

use App\Actions\Games\Concerns\AppliesTrafficShares;
use App\Actions\Games\Concerns\LocksGameDraft;
use App\Enums\GameAudience;
use App\Enums\GameFlowGoal;
use App\Enums\GameSetRole;
use App\Enums\GameVersionStatus;
use App\Exceptions\Games\CannotManageGameException;
use App\Models\Game;
use App\Models\GameContentSet;
use App\Models\GameFlowStep;
use App\Models\GameVersion;
use App\Models\GameVersionContentSet;
use App\Models\GameVersionPost;
use App\Models\User;
use App\Queries\Games\GameDraftQuery;
use App\Queries\Games\GameFlowFactsQuery;
use App\Queries\Games\GameTrafficQuery;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Drafts\ContentSetReport;
use App\Support\Games\Flow\ListedGoal;
use App\Support\Games\Publishing\GamePublishReadiness;
use App\Support\Games\Publishing\VersionSnapshotBuilder;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Snapshot\SnapshotDuelSet;
use App\Support\Observability\DomainLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Publishes a content set played through a flow as the game's next version:
 * frozen whole into its snapshot — the crowd's votes as they stand now, every
 * text with its translations, the profiles and the flow — numbered after the
 * last version ever published, never reusing a number.
 *
 * The game, the set and the flow are locked, in that order, so a save of
 * either cannot land halfway through the reading. Publishing is refused unless
 * the publish report finds everything ready. A new version gets no traffic,
 * unless it is asked to take over another version's: then, in each audience
 * and in each of its splits for a source or campaign, the other version's
 * share becomes the new version's.
 */
final class PublishGameVersionAction
{
    use AppliesTrafficShares;
    use LocksGameDraft;

    public function __construct(
        private readonly DomainLogger $logger,
        private readonly SiteFacts $facts,
    ) {}

    /** @throws CannotManageGameException */
    public function handle(User $admin, Game $game, int $contentSetId, int $flowId, ?int $takeOverFromVersionId = null): GameVersion
    {
        if (! $admin->can('manage-games')) {
            throw CannotManageGameException::becauseUserIsNotAllowed();
        }

        $version = DB::transaction(function () use ($admin, $game, $contentSetId, $flowId, $takeOverFromVersionId): GameVersion {
            $lockedAdmin = $this->lockAdministrator($admin);
            $locked = $this->lockGame((int) $game->id);
            $set = $this->lockContentSet($locked, $contentSetId);
            $flow = $this->lockFlow($locked, $flowId);

            $set->load(GameDraftQuery::FROZEN_SET_RELATIONS);
            $flow->load('steps');

            // The sets a Duel plays, locked after the main set in the order of their ids; the game's lock already keeps any other writer out.
            $duelSets = [];

            // A set no longer the game's is not locked: the flow's rules name it, and readiness holds the version back.
            $present = GameContentSet::query()->where('game_id', $locked->id)->whereKey(GameDraftQuery::duelSetIds($flow))->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            foreach ($present as $duelSetId) {
                $duelSets[$duelSetId] = ContentSetReport::of($this->lockContentSet($locked, $duelSetId)->load(GameDraftQuery::FROZEN_SET_RELATIONS));
            }

            $report = ContentSetReport::of($set);
            $drafts = array_values($flow->steps->map(fn (GameFlowStep $step) => $step->draft())->all());
            $readiness = GamePublishReadiness::of($locked, $report, $flow, array_values(Game::query()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()), app(GameFlowFactsQuery::class)->for($drafts, (int) $locked->id), $duelSets);

            if (! $readiness->isReady()) {
                throw CannotManageGameException::because('This version can’t be published yet: '.$readiness->problems()[0]);
            }

            $snapshot = VersionSnapshotBuilder::build($locked, $report, $flow, $duelSets);
            $number = $locked->last_version_number + 1;

            $version = new GameVersion;
            $version->forceFill([
                'game_id' => $locked->id,
                'number' => $number,
                'status' => GameVersionStatus::Active,
                'content_set_id' => $set->id,
                'flow_id' => $flow->id,
                'snapshot' => $snapshot->toArray(),
                'goal' => $snapshot->flowGoal instanceof GameFlowGoal ? $snapshot->flowGoal : null,
                'goal_id' => $snapshot->flowGoal instanceof ListedGoal ? $snapshot->flowGoal->id : null,
                'snapshot_schema' => $snapshot->schema,
                'round_count' => $snapshot->roundCount(),
                'scored_round_count' => $snapshot->scoredRoundCount(),
                'max_score' => $snapshot->maxScore(),
                'published_by_user_id' => $lockedAdmin->id,
                'published_at' => now(),
            ])->save();

            $version->assets()->sync($snapshot->uploadedAssetIds());

            $now = now();
            GameVersionContentSet::query()->insert(array_map(fn (array $use): array => [
                'version_id' => $version->id,
                'content_set_id' => $use['content_set_id'],
                'role' => $use['role']->value,
                'rung' => $use['rung'],
                'created_at' => $now,
                'updated_at' => $now,
            ], self::setUses($set->id, $snapshot)));

            foreach ($snapshot->postIds() as $postId) {
                GameVersionPost::query()->create(['version_id' => $version->id, 'post_id' => $postId]);
            }

            $locked->forceFill([
                'last_version_number' => $number,
                'first_published_at' => $locked->first_published_at ?? now(),
            ]);
            $this->touchGame($locked, $lockedAdmin);

            if ($takeOverFromVersionId !== null) {
                $this->takeOver($locked, $takeOverFromVersionId, (int) $version->id, $lockedAdmin);
            }

            $game->setRawAttributes($locked->getAttributes(), true);

            return $version;
        });

        $this->logger->info('game.version.published', ['game_id' => $game->id, 'version_id' => $version->id, 'number' => $version->number, 'admin_id' => $admin->id]);

        // The members whose post pictures it uses, for Engagement: once a post and game.
        $this->facts->picturesInGame((int) $game->id, (int) $version->id, CarbonImmutable::now());

        return $version;
    }

    /** In each audience, and each of its splits, the share the old version has becomes the new version's. */
    private function takeOver(Game $game, int $fromVersionId, int $toVersionId, User $admin): void
    {
        foreach (GameAudience::cases() as $audience) {
            foreach (app(GameTrafficQuery::class)->currentPeriods((int) $game->id, $audience) as $current) {
                $shares = $current->shares();

                if (! isset($shares[$fromVersionId])) {
                    continue;
                }

                $shares[$toVersionId] = ($shares[$toVersionId] ?? 0) + $shares[$fromVersionId];
                unset($shares[$fromVersionId]);
                $this->applyShares($game, $audience, $shares, $admin, $current->scope());
            }
        }
    }

    /**
     * Every set the version froze and as what: the main set, each rival's
     * set with its place, each rematch set.
     *
     * @return list<array{content_set_id: int, role: GameSetRole, rung: int|null}>
     */
    public static function setUses(int $mainSetId, GameVersionSnapshot $snapshot): array
    {
        $uses = [['content_set_id' => $mainSetId, 'role' => GameSetRole::Main, 'rung' => null]];

        foreach ($snapshot->duel->rungs ?? [] as $at => $rung) {
            $uses[] = ['content_set_id' => SnapshotDuelSet::idOf($rung['set']), 'role' => GameSetRole::Rung, 'rung' => $at];
        }

        foreach ($snapshot->duel->rematchSets ?? [] as $key) {
            $uses[] = ['content_set_id' => SnapshotDuelSet::idOf($key), 'role' => GameSetRole::Rematch, 'rung' => null];
        }

        return $uses;
    }
}
