<?php

namespace App\Support\Push;

use App\Support\Games\Snapshot\SnapshotDuel;
use App\Support\Games\Snapshot\SnapshotRound;

/**
 * What a version's Duel brings that an earlier one didn't
 * (docs/architecture/push.md, "Duel pushes"): its rivals on a ladder for the
 * first time, or on rounds of posts they weren't fought on before. Pure.
 */
final class NewDuelRivals
{
    /** @return list<array{persona: int, handle: string, set: string}> the new rivals, in the ladder's order */
    public static function of(?SnapshotDuel $before, ?SnapshotDuel $after): array
    {
        if ($after === null) {
            return [];
        }

        $fought = [];

        foreach ($before === null ? [] : $before->rungs as $rung) {
            foreach (self::rounds($before, $rung['set']) as $round) {
                $fought[$rung['persona'].'|'.$round] = true;
            }
        }

        $new = [];

        foreach ($after->rungs as $rung) {
            $rounds = self::rounds($after, $rung['set']);

            if ($rung['name'] !== '' && $rounds !== [] && array_filter($rounds, fn (string $round): bool => ! isset($fought[$rung['persona'].'|'.$round])) !== []) {
                // Named as the duel's screens name it.
                $new[] = ['persona' => $rung['persona'], 'handle' => '@'.$rung['name'], 'set' => $rung['set']];
            }
        }

        return $new;
    }

    /** @return list<string> */
    private static function rounds(SnapshotDuel $duel, string $set): array
    {
        return array_map(fn (SnapshotRound $round): string => $round->key, $duel->set($set)->rounds ?? []);
    }
}
