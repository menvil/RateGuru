<?php

namespace App\Queries\Games;

use App\Models\GameContentSet;
use App\Support\Games\Drafts\ContentSetReport;
use App\Support\Games\Drafts\PersonaPicksFiller;

/**
 * A game's content sets as a Duel's ladder may use them, for the Flow
 * editor: each with how many of its rounds score and have an answer as the
 * saved rounds stand, and the Personas who chose in every round — each with
 * how many rounds it matches, its strength — weakest first. A Persona stands
 * on a ladder only for a set it answered whole, and only while it is a
 * Persona.
 */
final class GameDuelSetsQuery
{
    /** @return list<array{id: int, name: string, archived: bool, rounds: int, decided: int, personas: list<array{id: int, name: string, matches: int}>}> */
    public function for(int $gameId): array
    {
        $sets = GameContentSet::query()->where('game_id', $gameId)
            ->with(['rounds.options.post.imageAsset.variants', 'rounds.options.asset.variants', 'rounds.personaPicks.persona', 'profiles'])
            ->orderBy('position')->orderBy('id')->get();
        $out = [];

        foreach ($sets as $set) {
            $report = ContentSetReport::of($set);
            $answers = [];
            $byPersona = [];

            foreach ($set->rounds as $round) {
                $check = $report->rounds[(int) $round->id] ?? null;
                $answers['r'.$round->id] = ['scored' => $check !== null ? $check->scored : ! $round->unscored, 'answer' => $check?->decided];

                foreach ($round->personaPicks as $pick) {
                    $byPersona[(int) $pick->persona_user_id]['picks']['r'.$round->id] = (int) $pick->option_position;
                    $byPersona[(int) $pick->persona_user_id]['user'] = $pick->persona;
                }
            }

            $personas = [];

            foreach ($byPersona as $id => $persona) {
                if (count($persona['picks']) !== $set->rounds->count() || ! ($persona['user']?->isPersona() ?? false)) {
                    continue;
                }

                $personas[] = ['id' => (int) $id, 'name' => '@'.$persona['user']->username, 'matches' => PersonaPicksFiller::matches($persona['picks'], $answers)];
            }

            usort($personas, fn (array $a, array $b): int => [$a['matches'], $a['name']] <=> [$b['matches'], $b['name']]);
            $out[] = [
                'id' => (int) $set->id,
                'name' => $set->name,
                'archived' => $set->isArchived(),
                'rounds' => $set->rounds->count(),
                'decided' => count(array_filter($answers, fn (array $round): bool => $round['scored'] && $round['answer'] !== null)),
                'personas' => $personas,
            ];
        }

        return $out;
    }
}
