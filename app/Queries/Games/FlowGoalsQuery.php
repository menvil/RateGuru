<?php

namespace App\Queries\Games;

use App\Models\Funnel;
use App\Queries\Traffic\CampaignGoalsQuery;
use App\Support\Games\Flow\ListedGoal;

/**
 * The goals of Analytics → Funnels a game's flow can have: those
 * administrators made, by name, and the site's own but the ones the game
 * counts itself (BuiltInGoal::ofFlow()), each as it is asked of this game.
 * One a flow has already stays its goal though archived.
 */
final readonly class FlowGoalsQuery
{
    public function __construct(private CampaignGoalsQuery $goals) {}

    /**
     * @param  int|null  $chosen  the goal the flow has, listed though archived
     * @return array{own: list<ListedGoal>, site: list<ListedGoal>, archived: ListedGoal|null}
     */
    public function offered(int $gameId, ?int $chosen): array
    {
        $offered = $this->goals->offered();
        $kept = $chosen === null ? null : $this->goals->find($chosen);
        $of = fn (Funnel $goal): ListedGoal => ListedGoal::of($goal, $gameId);

        return [
            'own' => array_values($offered['own']->map($of)->all()),
            'site' => array_values($offered['builtIn']->filter(fn (Funnel $goal): bool => $goal->built_in?->ofFlow() === null)->map($of)->all()),
            'archived' => $kept !== null && $kept->isArchived() ? $of($kept) : null,
        ];
    }

    /** The goal of this ID as it is asked of the game; none of one that is gone, or no goal. */
    public function find(int $gameId, int $id): ?ListedGoal
    {
        $goal = $this->goals->find($id);

        return $goal === null ? null : ListedGoal::of($goal, $gameId);
    }
}
