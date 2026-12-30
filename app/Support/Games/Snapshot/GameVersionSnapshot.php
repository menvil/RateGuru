<?php

namespace App\Support\Games\Snapshot;

use App\Contracts\Games\FlowGoal;
use App\Enums\GameFlowGoal;
use App\Enums\GameMechanic;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Flow\ListedGoal;
use App\Support\Games\Results\ResultProfileCoverage;
use App\Support\Games\Results\ResultProfileRange;
use InvalidArgumentException;

/**
 * Everything a published version plays from, read from its stored snapshot:
 * the game's texts and cover, scoring, rounds with the crowd's votes as they
 * stood, result profiles, the Personas' choices in those rounds, the flow,
 * and — with a Duel in it — the sets the duel plays and its ladder. A stored
 * snapshot is never rewritten; a later shape of it gets a new schema number
 * and a reader of its own.
 */
final readonly class GameVersionSnapshot
{
    /**
     * The shape written now: the second adds the flow's goal, the third the
     * Personas' choices and a Duel's sets and ladder. Earlier shapes are still
     * read, without them.
     */
    public const SCHEMA = 3;

    /**
     * The shape of a flow with a goal of Analytics → Funnels: the fourth adds
     * what it counts. Written of such a flow alone, so a release that doesn't
     * know such goals reads every other version.
     */
    public const SCHEMA_WITH_LISTED_GOAL = 4;

    /**
     * @param  list<SnapshotRound>  $rounds
     * @param  list<SnapshotProfile>  $profiles
     * @param  list<SnapshotStep>  $steps
     * @param  list<string>  $locales
     * @param  list<SnapshotPersona>  $personas  the Personas' choices in the main set's rounds
     */
    public function __construct(
        public int $gameId,
        public string $slug,
        public GameMechanic $mechanic,
        public LocalizedText $title,
        public LocalizedText $description,
        public ?int $coverAssetId,
        public int $pointsPerRound,
        public int $crowdMinVotes,
        public int $crowdMinGap,
        public array $rounds,
        public array $profiles,
        public int $flowId,
        public string $flowName,
        public array $steps,
        public array $locales,
        public ?FlowGoal $flowGoal = null,
        public array $personas = [],
        public ?SnapshotDuel $duel = null,
        public int $schema = self::SCHEMA,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        if (! in_array($data['schema'] ?? null, [1, 2, self::SCHEMA, self::SCHEMA_WITH_LISTED_GOAL], true)) {
            throw new InvalidArgumentException('Unknown game version snapshot schema.');
        }

        $game = (array) $data['game'];
        $scoring = (array) $data['scoring'];
        $flow = (array) $data['flow'];

        return new self(
            gameId: (int) $game['id'],
            slug: (string) $game['slug'],
            mechanic: GameMechanic::from((string) $game['mechanic']),
            title: LocalizedText::of($game['title'] ?? []),
            description: LocalizedText::of($game['description'] ?? []),
            coverAssetId: isset($game['cover_asset_id']) ? (int) $game['cover_asset_id'] : null,
            pointsPerRound: (int) $scoring['points_per_round'],
            crowdMinVotes: (int) $scoring['crowd_min_votes'],
            crowdMinGap: (int) $scoring['crowd_min_gap'],
            rounds: array_values(array_map(fn (array $round): SnapshotRound => SnapshotRound::fromArray($round), (array) $data['rounds'])),
            profiles: array_values(array_map(fn (array $profile): SnapshotProfile => SnapshotProfile::fromArray($profile), (array) $data['profiles'])),
            flowId: (int) $flow['id'],
            flowName: (string) $flow['name'],
            steps: array_values(array_map(fn (array $step): SnapshotStep => SnapshotStep::fromArray($step), (array) $flow['steps'])),
            locales: array_values(array_map('strval', (array) ($data['locales'] ?? []))),
            flowGoal: is_array($flow['listed_goal'] ?? null) ? ListedGoal::fromArray($flow['listed_goal']) : GameFlowGoal::tryFrom((string) ($flow['goal'] ?? '')),
            personas: SnapshotPersona::listFromArray((array) ($data['personas'] ?? [])),
            duel: isset($data['duel']) && is_array($data['duel']) ? SnapshotDuel::fromArray($data['duel']) : null,
            schema: (int) $data['schema'],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema' => $this->schema,
            'game' => [
                'id' => $this->gameId,
                'slug' => $this->slug,
                'mechanic' => $this->mechanic->value,
                'title' => $this->title->toArray(),
                'description' => $this->description->toArray(),
                'cover_asset_id' => $this->coverAssetId,
            ],
            'scoring' => [
                'points_per_round' => $this->pointsPerRound,
                'crowd_min_votes' => $this->crowdMinVotes,
                'crowd_min_gap' => $this->crowdMinGap,
            ],
            'rounds' => array_map(fn (SnapshotRound $round): array => $round->toArray(), $this->rounds),
            'profiles' => array_map(fn (SnapshotProfile $profile): array => $profile->toArray(), $this->profiles),
            'flow' => [
                'id' => $this->flowId,
                'name' => $this->flowName,
                'steps' => array_map(fn (SnapshotStep $step): array => $step->toArray(), $this->steps),
                ...($this->schema >= 2 ? ['goal' => $this->flowGoal instanceof GameFlowGoal ? $this->flowGoal->value : null] : []),
                ...($this->schema >= self::SCHEMA_WITH_LISTED_GOAL ? ['listed_goal' => $this->flowGoal instanceof ListedGoal ? $this->flowGoal->toArray() : null] : []),
            ],
            'locales' => $this->locales,
            ...($this->schema >= 3 ? [
                'personas' => array_map(fn (SnapshotPersona $persona): array => $persona->toArray(), $this->personas),
                'duel' => $this->duel?->toArray(),
            ] : []),
        ];
    }

    public function roundCount(): int
    {
        return count($this->rounds);
    }

    public function scoredRoundCount(): int
    {
        return SnapshotRound::scoredCount($this->rounds);
    }

    public function maxScore(): int
    {
        return $this->scoredRoundCount() * $this->pointsPerRound;
    }

    public function round(int $index): ?SnapshotRound
    {
        return $this->rounds[$index] ?? null;
    }

    public function profileFor(int $matches): ?SnapshotProfile
    {
        $index = ResultProfileCoverage::profileFor(
            array_map(fn (SnapshotProfile $profile): ResultProfileRange => new ResultProfileRange($profile->name->english(), $profile->min, $profile->max), $this->profiles),
            $matches,
        );

        return $index === null ? null : $this->profiles[$index];
    }

    public function profile(string $key): ?SnapshotProfile
    {
        return SnapshotProfile::find($this->profiles, $key);
    }

    public function step(string $key): ?SnapshotStep
    {
        foreach ($this->steps as $step) {
            if ($step->key === $key) {
                return $step;
            }
        }

        return null;
    }

    /** @return list<FlowStepDraft> */
    public function flowSteps(): array
    {
        return array_map(fn (SnapshotStep $step): FlowStepDraft => $step->draft(), $this->steps);
    }

    /**
     * Whether every scored round is decided by the crowd, so a result can be
     * told as matching the crowd rather than as being right.
     */
    public function scoresByCrowdOnly(): bool
    {
        return SnapshotRound::scoreByCrowdOnly($this->rounds);
    }

    /** @return list<int> the posts the version shows, a Duel's sets' included */
    public function postIds(): array
    {
        $ids = [];

        foreach ($this->allRounds() as $round) {
            foreach ($round->options as $option) {
                if ($option->postId !== null) {
                    $ids[] = $option->postId;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The main set's rounds that show one of these posts, counted from 1 as
     * the editor counts them; a Duel's own rounds are not among them.
     *
     * @param  list<int>  $postIds
     * @return list<int>
     */
    public function roundsShowing(array $postIds): array
    {
        $rounds = [];

        foreach ($this->rounds as $index => $round) {
            if ($round->shows($postIds)) {
                $rounds[] = $index + 1;
            }
        }

        return $rounds;
    }

    /**
     * The first of the Duel's sets that shows one of these posts, by its id;
     * null when none does.
     *
     * @param  list<int>  $postIds
     */
    public function duelSetShowing(array $postIds): ?int
    {
        foreach ($this->duel->sets ?? [] as $set) {
            foreach ($set->rounds as $round) {
                if ($round->shows($postIds)) {
                    return SnapshotDuelSet::idOf($set->key);
                }
            }
        }

        return null;
    }

    /**
     * The uploaded pictures the version shows — cover, uploaded options,
     * profiles' share images, a Duel's sets' included — which the version
     * keeps alive. A post's picture is the post's.
     *
     * @return list<int>
     */
    public function uploadedAssetIds(): array
    {
        $ids = $this->coverAssetId === null ? [] : [$this->coverAssetId];

        foreach ($this->allRounds() as $round) {
            foreach ($round->options as $option) {
                if ($option->postId === null && $option->assetId !== null) {
                    $ids[] = $option->assetId;
                }
            }
        }

        foreach ($this->allProfiles() as $profile) {
            if ($profile->shareAssetId !== null) {
                $ids[] = $profile->shareAssetId;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return list<SnapshotRound> the main set's rounds, then a Duel's sets' */
    private function allRounds(): array
    {
        $rounds = $this->rounds;

        foreach ($this->duel->sets ?? [] as $set) {
            array_push($rounds, ...$set->rounds);
        }

        return $rounds;
    }

    /** @return list<SnapshotProfile> the main set's profiles, then a Duel's sets' */
    private function allProfiles(): array
    {
        $profiles = $this->profiles;

        foreach ($this->duel->sets ?? [] as $set) {
            array_push($profiles, ...$set->profiles);
        }

        return $profiles;
    }
}
