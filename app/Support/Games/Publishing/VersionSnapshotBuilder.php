<?php

namespace App\Support\Games\Publishing;

use App\Enums\GameFlowStepType;
use App\Enums\GameOptionSource;
use App\Models\Game;
use App\Models\GameContentSet;
use App\Models\GameFlow;
use App\Models\GameFlowStep;
use App\Models\GameResultProfile;
use App\Models\GameRound;
use App\Models\GameRoundOption;
use App\Support\Games\Drafts\ContentSetReport;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Flow\FlowGoalRules;
use App\Support\Games\Flow\ListedGoal;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Snapshot\LocalizedText;
use App\Support\Games\Snapshot\SnapshotDuel;
use App\Support\Games\Snapshot\SnapshotDuelSet;
use App\Support\Games\Snapshot\SnapshotOption;
use App\Support\Games\Snapshot\SnapshotPersona;
use App\Support\Games\Snapshot\SnapshotProfile;
use App\Support\Games\Snapshot\SnapshotRound;
use App\Support\Games\Snapshot\SnapshotStep;
use Closure;
use LogicException;

/**
 * Freezes a game's content set and flow into a version's snapshot: every text
 * with the translations it has now, every round with the crowd's votes as they
 * stand now and the option that earns its point, the profiles, the Personas'
 * choices and the flow — and, for a flow with a Duel, the sets its ladder and
 * rematches play, each frozen the same way, and each rival's target: what it
 * matches on its set as frozen. From then on the version plays from this
 * alone.
 *
 * Built only from sets their reports found publishable; the reports' checks
 * are what decided each round's answer. The Personas' answers are read here,
 * whatever the caller loaded.
 */
final class VersionSnapshotBuilder
{
    /** @param  array<int, ContentSetReport>  $duelSets  the sets a Duel in the flow plays, by id */
    public static function build(Game $game, ContentSetReport $content, GameFlow $flow, array $duelSets = []): GameVersionSnapshot
    {
        if (! $content->isPublishable()) {
            throw new LogicException('Only a publishable content set can be frozen into a version.');
        }

        foreach ($duelSets as $report) {
            if (! $report->isPublishable()) {
                throw new LogicException('Only publishable content sets can be frozen into a Duel.');
            }
        }

        return self::assemble($game, $content, $flow, $duelSets);
    }

    /**
     * The same snapshot of a draft that is not publishable yet, for the admin
     * preview alone: a round whose point is not decided plays without one,
     * and nothing of it is ever stored.
     *
     * @param  array<int, ContentSetReport>  $duelSets
     */
    public static function buildForPreview(Game $game, ContentSetReport $content, GameFlow $flow, array $duelSets = []): GameVersionSnapshot
    {
        return self::assemble($game, $content, $flow, $duelSets);
    }

    /** @param  array<int, ContentSetReport>  $duelSets */
    private static function assemble(Game $game, ContentSetReport $content, GameFlow $flow, array $duelSets): GameVersionSnapshot
    {
        $set = $content->set;

        // The Personas' answers are part of what a version keeps: read here whatever the caller loaded.
        foreach ([$set, ...array_map(fn (ContentSetReport $report): GameContentSet => $report->set, $duelSets)] as $frozen) {
            $frozen->loadMissing('rounds.personaPicks.persona');
        }

        $locales = [LocalizedText::REFERENCE => true];

        $text = function (?string $english, ?array $translations) use (&$locales): LocalizedText {
            $value = LocalizedText::fromColumns($english, $translations);

            foreach (array_keys($value->toArray()) as $locale) {
                $locales[$locale] = true;
            }

            return $value;
        };

        $rounds = self::rounds($content, $text);
        $profiles = self::profiles($set, $text);

        $steps = array_values($flow->steps->map(function (GameFlowStep $step) use ($text): SnapshotStep {
            $texts = [];

            foreach (array_keys($step->type->texts()) as $key) {
                $texts[$key] = $text($step->text($key), $step->textTranslations($key));
            }

            return new SnapshotStep($step->key(), $step->type, $step->audience, $step->settings ?? [], $texts);
        })->all());

        $duelStep = $flow->steps->first(fn (GameFlowStep $step): bool => $step->type === GameFlowStepType::Duel);
        // Frozen before the languages are read: a Duel's set can be the only text in one.
        $duel = $duelStep !== null && $duelSets !== [] ? self::duel(DuelStepSettings::of($duelStep->settings ?? []), $duelSets, $text) : null;

        $goal = $flow->namedGoal() ?? FlowGoalRules::defaultFor(array_map(fn (SnapshotStep $step) => $step->draft(), $steps));

        return new GameVersionSnapshot(
            gameId: (int) $game->id,
            slug: $game->slug,
            mechanic: $game->mechanic,
            title: $text($game->title, $game->title_translations),
            description: $text($game->description, $game->description_translations),
            coverAssetId: $game->cover_asset_id,
            pointsPerRound: $set->points_per_round,
            crowdMinVotes: $set->crowd_min_votes,
            crowdMinGap: $set->crowd_min_gap,
            rounds: $rounds,
            profiles: $profiles,
            flowId: (int) $flow->id,
            flowName: $flow->name,
            steps: $steps,
            locales: array_keys($locales),
            flowGoal: $goal,
            personas: self::personas($set),
            duel: $duel,
            schema: $goal instanceof ListedGoal ? GameVersionSnapshot::SCHEMA_WITH_LISTED_GOAL : GameVersionSnapshot::SCHEMA,
        );
    }

    /**
     * A Duel's sets, each frozen as the main set is, and its ladder: each
     * rival with its name now and its target on its set as frozen. A rival or
     * a rematch whose set is not given is left out.
     *
     * @param  array<int, ContentSetReport>  $reports
     */
    private static function duel(DuelStepSettings $settings, array $reports, Closure $text): SnapshotDuel
    {
        $sets = [];
        $names = [];

        foreach ($reports as $id => $report) {
            $set = $report->set;
            $sets[SnapshotDuelSet::keyOf((int) $id)] = self::duelSetOf($report, $text);

            foreach ($set->rounds as $round) {
                foreach ($round->personaPicks as $pick) {
                    $names[(int) $pick->persona_user_id] ??= (string) $pick->persona?->username;
                }
            }
        }

        $rungs = [];

        foreach ($settings->rungs as $rung) {
            $set = $sets[SnapshotDuelSet::keyOf($rung['set'])] ?? null;

            if ($set !== null) {
                $rungs[] = ['persona' => $rung['persona'], 'name' => $names[$rung['persona']] ?? '', 'set' => $set->key, 'target' => $set->matchesOf($rung['persona']) ?? 0];
            }
        }

        $rematchSets = array_values(array_filter(array_map(fn (int $id): string => SnapshotDuelSet::keyOf($id), $settings->rematchSets), fn (string $key): bool => isset($sets[$key])));

        return new SnapshotDuel($sets, $rungs, $rematchSets);
    }

    /**
     * A set as a Duel would freeze it now — for the admin's comparison with
     * a version that froze it, never stored.
     */
    public static function duelSetPreview(ContentSetReport $report): SnapshotDuelSet
    {
        $report->set->loadMissing('rounds.personaPicks.persona');

        return self::duelSetOf($report, fn (?string $english, ?array $translations): LocalizedText => LocalizedText::fromColumns($english, $translations));
    }

    private static function duelSetOf(ContentSetReport $report, Closure $text): SnapshotDuelSet
    {
        $set = $report->set;

        return new SnapshotDuelSet(
            key: SnapshotDuelSet::keyOf((int) $set->id),
            name: $set->name,
            pointsPerRound: $set->points_per_round,
            crowdMinVotes: $set->crowd_min_votes,
            crowdMinGap: $set->crowd_min_gap,
            rounds: self::rounds($report, $text),
            profiles: self::profiles($set, $text),
            personas: self::personas($set),
        );
    }

    /**
     * The Personas' choices in a set's rounds, by round key, in the order of
     * their ids: only a Persona still one, that chose in every round — what
     * the editors offer for a rival, and what a result is compared with.
     *
     * @return list<SnapshotPersona>
     */
    private static function personas(GameContentSet $set): array
    {
        $picks = [];
        $personas = [];

        foreach ($set->rounds as $round) {
            foreach ($round->personaPicks as $pick) {
                $picks[(int) $pick->persona_user_id]['r'.$round->id] = (int) $pick->option_position;
                $personas[(int) $pick->persona_user_id] = $pick->persona?->isPersona() ?? false;
            }
        }

        $picks = array_filter($picks, fn (array $chosen, int $userId): bool => $personas[$userId] && count($chosen) === $set->rounds->count(), ARRAY_FILTER_USE_BOTH);
        ksort($picks);

        return array_map(fn (int $userId, array $chosen): SnapshotPersona => new SnapshotPersona($userId, $chosen), array_keys($picks), array_values($picks));
    }

    /** @return list<SnapshotRound> */
    private static function rounds(ContentSetReport $content, Closure $text): array
    {
        return array_values($content->set->rounds->map(function (GameRound $round) use ($content, $text): SnapshotRound {
            $check = $content->rounds[(int) $round->id];

            return new SnapshotRound(
                key: 'r'.$round->id,
                question: $text($round->question, $round->question_translations),
                description: $text($round->description, $round->description_translations),
                reveal: $text($round->reveal_message, $round->reveal_message_translations),
                mode: $check->mode,
                scored: $check->scored,
                showCrowd: $round->show_crowd,
                answer: $check->answer ?? $check->decided,
                options: array_values($round->options->map(function (GameRoundOption $option) use ($text): SnapshotOption {
                    $post = $option->source === GameOptionSource::Post ? $option->post : null;

                    return new SnapshotOption(
                        position: $option->position,
                        source: $option->source,
                        postId: $post?->id,
                        assetId: $post !== null ? $post->image_asset_id : $option->asset_id,
                        label: $text($option->label, $option->label_translations),
                        upvotes: $post === null ? 0 : (int) $post->upvotes_count,
                        downvotes: $post === null ? 0 : (int) $post->downvotes_count,
                    );
                })->all()),
            );
        })->all());
    }

    /** @return list<SnapshotProfile> */
    private static function profiles(GameContentSet $set, Closure $text): array
    {
        return array_values($set->profiles->map(fn (GameResultProfile $profile): SnapshotProfile => new SnapshotProfile(
            key: $profile->key,
            name: $text($profile->name, $profile->name_translations),
            description: $text($profile->description, $profile->description_translations),
            min: $profile->min_matches,
            max: $profile->max_matches,
            icon: $profile->icon,
            shareText: $text($profile->share_text, $profile->share_text_translations),
            shareAssetId: $profile->share_asset_id,
        ))->all());
    }
}
