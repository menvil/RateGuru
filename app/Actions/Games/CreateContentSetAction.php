<?php

namespace App\Actions\Games;

use App\Actions\Games\Concerns\LocksGameDraft;
use App\Actions\Translations\RecordProjectTranslationSourceAction;
use App\Exceptions\Games\CannotManageGameException;
use App\Models\Game;
use App\Models\GameContentSet;
use App\Models\GameRoundPersonaPick;
use App\Models\User;
use App\Support\Translations\ProjectContentSection;
use Illuminate\Support\Facades\DB;

/**
 * Adds a content set to a game: an empty one, or a copy of another set of the
 * game — its scoring, rounds, options, profiles and their translations, and
 * the Personas' choices in its rounds; the uploaded pictures shared rather
 * than copied. Nothing published changes.
 */
final class CreateContentSetAction
{
    use LocksGameDraft;

    public const NAME_MAX = 80;

    /** The Personas' choices one insert writes. */
    private const PICKS_PER_INSERT = 500;

    public function __construct(private readonly RecordProjectTranslationSourceAction $sources) {}

    /** @throws CannotManageGameException */
    public function handle(User $admin, Game $game, string $name, ?int $copyOfSetId = null): GameContentSet
    {
        if (! $admin->can('manage-games')) {
            throw CannotManageGameException::becauseUserIsNotAllowed();
        }

        $name = mb_substr(trim($name), 0, self::NAME_MAX);

        if ($name === '') {
            throw CannotManageGameException::because('Give the content set a name.');
        }

        return DB::transaction(function () use ($admin, $game, $name, $copyOfSetId): GameContentSet {
            $lockedAdmin = $this->lockAdministrator($admin);
            $locked = $this->lockGame((int) $game->id);
            $source = $copyOfSetId !== null ? $this->lockContentSet($locked, $copyOfSetId)->load(['rounds.options', 'rounds.personaPicks', 'profiles']) : null;

            $set = new GameContentSet;
            $set->forceFill([
                'game_id' => $locked->id,
                'name' => $name,
                'position' => (int) GameContentSet::query()->where('game_id', $locked->id)->max('position') + 1,
                'points_per_round' => $source !== null ? $source->points_per_round : 1,
                'crowd_min_votes' => $source !== null ? $source->crowd_min_votes : (int) config('games.crowd.min_votes'),
                'crowd_min_gap' => $source !== null ? $source->crowd_min_gap : (int) config('games.crowd.min_gap'),
            ])->save();

            if ($source !== null) {
                $picks = [];

                foreach ($source->rounds as $round) {
                    $copy = $round->replicate(['content_set_id']);
                    $copy->forceFill(['content_set_id' => $set->id])->save();
                    $this->sources->copy(ProjectContentSection::GameRounds, (int) $round->id, (int) $copy->id);

                    foreach ($round->options as $option) {
                        $optionCopy = $option->replicate(['round_id']);
                        $optionCopy->forceFill(['round_id' => $copy->id])->save();
                        $this->sources->copy(ProjectContentSection::GameRoundOptions, (int) $option->id, (int) $optionCopy->id);
                    }

                    foreach ($round->personaPicks as $pick) {
                        $picks[] = ['round_id' => $copy->id, 'persona_user_id' => $pick->persona_user_id, 'option_position' => $pick->option_position, 'created_at' => now(), 'updated_at' => now()];
                    }
                }

                // Up to 60 Personas in every round: written in batches, not a row at a time.
                foreach (array_chunk($picks, self::PICKS_PER_INSERT) as $batch) {
                    GameRoundPersonaPick::query()->insert($batch);
                }

                foreach ($source->profiles as $profile) {
                    $profileCopy = $profile->replicate(['content_set_id']);
                    $profileCopy->forceFill(['content_set_id' => $set->id])->save();
                    $this->sources->copy(ProjectContentSection::GameResultProfiles, (int) $profile->id, (int) $profileCopy->id);
                }
            }

            $this->touchGame($locked, $lockedAdmin);

            return $set;
        });
    }
}
