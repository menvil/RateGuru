<?php

namespace App\Actions\Engagement;

use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\EngagementLadder;
use App\Models\EngagementLadderStep;
use App\Models\EngagementXpGroup;
use App\Models\EngagementXpRule;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Saves what Engagement → Levels and XP edits (docs/admin/engagement.md): a
 * rule's XP and daily limit, a finished game's options, a group's daily cap,
 * and the names and thresholds of the site's levels. Only the values given
 * are written, each over its row as stored now, so a value another
 * administrator saved meanwhile, and this save did not touch, keeps theirs.
 *
 * Everything is written in one transaction, the administrator's row locked
 * first and asked again whether they may manage Engagement. The levels are
 * checked as they will stand — level 1 from 0, each level above the one
 * before. A change applies from now on: XP already given, and a level once
 * reached, stay as they are.
 */
final class SaveEngagementXpSettingsAction
{
    use LocksActorForWrite;

    /** The most XP one fact may give. */
    public const int MOST_XP = 10_000;

    /** The most facts of a signal that may give XP in a member's day. */
    public const int MOST_DAILY_LIMIT = 1_000;

    /** The most XP a group may give in a member's day. */
    public const int MOST_DAILY_CAP = 100_000;

    /** The most XP a level may start at. */
    public const int MOST_THRESHOLD = 10_000_000;

    /** The longest a level's name may be (engagement_ladder_steps.name). */
    public const int NAME_LENGTH = 40;

    /** The options a finished game's rule reads, and the most each may be. */
    public const array GAME_OPTIONS = ['finished' => self::MOST_XP, 'best' => self::MOST_XP, 'replay_percent' => 100];

    /**
     * @param  array{
     *     rules?: array<string, array{xp?: int, daily_limit?: int|null, options?: array<string, int>}>,
     *     groups?: array<string, array{daily_cap?: int|null}>,
     *     levels?: array<int, array{name?: string, threshold?: int}>
     * }  $changes  rules by signal, groups by key and the site's levels by position; a null limit or cap is none
     *
     * @throws CannotManageEngagementException
     */
    public function handle(User $admin, array $changes): void
    {
        DB::transaction(function () use ($admin, $changes): void {
            $locked = $this->lockActor($admin);

            if ($locked === null || ! Gate::forUser($locked)->allows('manage-engagement')) {
                throw CannotManageEngagementException::becauseUserIsNotAllowed();
            }

            foreach ($changes['rules'] ?? [] as $signal => $values) {
                $this->saveRule((string) $signal, $values);
            }

            foreach ($changes['groups'] ?? [] as $key => $values) {
                $this->saveGroup((string) $key, $values);
            }

            if (($changes['levels'] ?? []) !== []) {
                $this->saveLevels($changes['levels']);
            }
        });

        // Every fact recorded reads the signals worth XP from this cache.
        Cache::forget(EngagementXpRule::SIGNALS_KEY);
    }

    /** @param  array{xp?: int, daily_limit?: int|null, options?: array<string, int>}  $values */
    private function saveRule(string $signal, array $values): void
    {
        $rule = EngagementXpRule::query()->where('signal', $signal)->lockForUpdate()->first()
            ?? throw CannotManageEngagementException::because("There is no XP rule for {$signal}, so nothing was saved.");

        if (array_key_exists('xp', $values)) {
            $rule->xp = self::whole($values['xp'], self::MOST_XP);
        }

        if (array_key_exists('daily_limit', $values)) {
            // None for no limit: a limit of 0 would give nothing, which an XP of 0 already says.
            $rule->daily_limit = $values['daily_limit'] === null ? null : self::whole($values['daily_limit'], self::MOST_DAILY_LIMIT, 1);
        }

        if (($values['options'] ?? []) !== []) {
            if ($signal !== EngagementSignal::GameCompleted->value) {
                throw new InvalidArgumentException("Only a finished game's rule has options, not {$signal}'s.");
            }

            $options = is_array($rule->options) ? $rule->options : [];

            foreach ($values['options'] as $key => $value) {
                if (! array_key_exists($key, self::GAME_OPTIONS)) {
                    throw new InvalidArgumentException("A finished game's rule has no option {$key}.");
                }

                $options[$key] = self::whole($value, self::GAME_OPTIONS[$key]);
            }

            $rule->options = $options;
        }

        $rule->save();
    }

    /** @param  array{daily_cap?: int|null}  $values */
    private function saveGroup(string $key, array $values): void
    {
        $group = EngagementXpGroup::query()->where('key', $key)->lockForUpdate()->first()
            ?? throw CannotManageEngagementException::because("There is no XP group {$key}, so nothing was saved.");

        if (array_key_exists('daily_cap', $values)) {
            // None for no cap, as a rule's limit.
            $group->daily_cap = $values['daily_cap'] === null ? null : self::whole($values['daily_cap'], self::MOST_DAILY_CAP, 1);
        }

        $group->save();
    }

    /** @param  array<int, array{name?: string, threshold?: int}>  $levels */
    private function saveLevels(array $levels): void
    {
        $ladder = EngagementLadder::query()->where('key', EngagementLadder::SITE)->lockForUpdate()->first()
            ?? throw CannotManageEngagementException::because('The site has no levels, so nothing was saved.');
        $steps = EngagementLadderStep::query()->where('ladder_id', $ladder->id)->orderBy('position')->lockForUpdate()->get()->keyBy('position');

        foreach ($levels as $position => $values) {
            $step = $steps->get($position)
                ?? throw CannotManageEngagementException::because("There is no level {$position}, so nothing was saved.");

            if (array_key_exists('name', $values)) {
                $name = trim($values['name']);

                if ($name === '' || mb_strlen($name) > self::NAME_LENGTH) {
                    throw new InvalidArgumentException('A level’s name is 1 to '.self::NAME_LENGTH.' characters.');
                }

                $step->name = $name;
            }

            if (array_key_exists('threshold', $values)) {
                $step->threshold = self::whole($values['threshold'], self::MOST_THRESHOLD);
            }
        }

        // The levels as they will stand: this save's values over what is stored now, which another administrator may
        // have changed since the page was read.
        $previous = null;

        foreach ($steps as $step) {
            if ($previous === null ? $step->threshold !== 0 : $step->threshold <= $previous) {
                throw CannotManageEngagementException::because('Each level has to start above the one before, and level 1 at 0 XP. Someone may have changed the levels after you opened them: reload to see them as saved.');
            }

            $previous = $step->threshold;
        }

        // Only a step this save changed is written.
        foreach ($steps as $step) {
            $step->save();
        }
    }

    /** A whole number from `least` to `most`: anything else is a caller's mistake, never an administrator's. */
    private static function whole(mixed $value, int $most, int $least = 0): int
    {
        if (! is_int($value) || $value < $least || $value > $most) {
            throw new InvalidArgumentException("Expected a whole number from {$least} to {$most}.");
        }

        return $value;
    }
}
