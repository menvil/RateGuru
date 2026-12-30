<?php

namespace App\Support\Games\Publishing;

use App\Enums\GameFlowStepType;
use App\Enums\GameStatus;
use App\Models\Game;
use App\Models\GameFlow;
use App\Models\GameFlowStep;
use App\Support\Games\Drafts\ContentSetReport;
use App\Support\Games\Flow\FlowFacts;
use App\Support\Games\Flow\FlowGoalRules;
use App\Support\Games\Flow\FlowIssue;
use App\Support\Games\Flow\GameFlowValidator;

/**
 * Whether a content set played through a flow can be published as a version
 * of its game, line by line: the set's rounds, its result profiles, the flow.
 * Publishing is refused unless every line passes; the editor shows the same
 * lines.
 */
final readonly class GamePublishReadiness
{
    /**
     * @param  list<ReadinessLine>  $lines
     * @param  list<FlowIssue>  $flowIssues
     */
    private function __construct(
        public array $lines,
        public array $flowIssues,
    ) {}

    /**
     * @param  list<int>  $existingGameIds  the games a Next Game step may name
     */
    /** @param  array<int, ContentSetReport>  $duelSets  the sets a Duel in the flow plays, by id */
    public static function of(Game $game, ContentSetReport $content, GameFlow $flow, array $existingGameIds, ?FlowFacts $facts = null, array $duelSets = []): self
    {
        $lines = [];
        $set = $content->set;

        // An archived game is out of Translation Center and of the site: it is restored before it gets a version.
        if ($game->status === GameStatus::Archived) {
            $lines[] = new ReadinessLine('game', false, 'The game is archived. Restore it before publishing a version.');
        }

        if ($set->isArchived()) {
            $lines[] = new ReadinessLine('content', false, "The content set “{$set->name}” is archived. Restore it or choose another.");
        }

        if ($content->setIssues !== []) {
            foreach ($content->setIssues as $issue) {
                $lines[] = new ReadinessLine('content', false, $issue);
            }
        } else {
            $total = count($content->rounds);
            $broken = $content->roundsWithIssues();
            $lines[] = $broken === 0
                ? new ReadinessLine('content', true, $total === 1 ? '1 round ready.' : "{$total} rounds ready.")
                : new ReadinessLine('content', false, "{$broken} of {$total} rounds need attention in Content.");
        }

        if ($content->rounds !== []) {
            $lines[] = $content->profileIssues === []
                ? new ReadinessLine('results', true, 'Every result has a profile.')
                : new ReadinessLine('results', false, "Result profiles don't cover every result from 0 to {$content->scoredRounds} matches. Fix them in Content → Results.");
        }

        if ($flow->isArchived()) {
            $lines[] = new ReadinessLine('flow', false, "The flow “{$flow->name}” is archived. Restore it or choose another.");
        }

        $steps = $flow->steps->map(fn (GameFlowStep $step) => $step->draft())->values()->all();
        $goal = $flow->namedGoal();
        $flowIssues = GameFlowValidator::issues($steps, $goal, $facts);
        // A flow is no set's own: how many rounds there are is known only of the two together.
        $past = $goal === null || $content->rounds === [] ? null : FlowGoalRules::roundPast($goal, count($content->rounds));

        if ($past !== null) {
            $lines[] = new ReadinessLine('flow', false, "The flow's goal “{$goal->label()}” is reached at round {$past}, and the content set has ".count($content->rounds).'. Choose another goal in Flow, or a longer set.');
        }

        foreach ($flow->steps as $index => $step) {
            if ($step->type !== GameFlowStepType::NextGame) {
                continue;
            }

            $next = $step->settings['next_game_id'] ?? null;

            if ($next !== null && ((int) $next === (int) $game->id || ! in_array((int) $next, $existingGameIds, true))) {
                $flowIssues[] = new FlowIssue($index, 'The next game must be another game of this site.');
            }
        }

        foreach ($duelSets as $duelSet) {
            $name = $duelSet->set->name;

            if ((int) $duelSet->set->id === (int) $set->id) {
                $lines[] = new ReadinessLine('duel', false, "“{$name}” is both the main game and a Duel's set. A player would meet the same pairs twice: choose another set for one of them.");

                continue;
            }

            if ($duelSet->setIssues !== []) {
                $lines[] = new ReadinessLine('duel', false, "The Duel's set “{$name}” isn't ready: {$duelSet->setIssues[0]}");
            } elseif ($duelSet->roundsWithIssues() > 0) {
                $lines[] = new ReadinessLine('duel', false, "The Duel's set “{$name}” has {$duelSet->roundsWithIssues()} of ".count($duelSet->rounds).' rounds that need attention. Fix them in Content.');
            } elseif ($duelSet->profileIssues !== []) {
                $lines[] = new ReadinessLine('duel', false, "The Duel's set “{$name}” has result profiles that don't cover every result. Fix them in Content → Results: they are the titles players win there.");
            }
        }

        $lines[] = $flowIssues === []
            ? new ReadinessLine('flow', true, 'Flow is valid: '.implode(' → ', $flow->steps->map(fn (GameFlowStep $step): string => $step->type->label())->all()).'.')
            : new ReadinessLine('flow', false, count($flowIssues) === 1 ? 'The flow has 1 problem. Fix it in Flow.' : 'The flow has '.count($flowIssues).' problems. Fix it in Flow.');

        return new self($lines, $flowIssues);
    }

    public function isReady(): bool
    {
        foreach ($this->lines as $line) {
            if (! $line->ok) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return array_values(array_map(
            fn (ReadinessLine $line): string => $line->text,
            array_filter($this->lines, fn (ReadinessLine $line): bool => ! $line->ok),
        ));
    }
}
