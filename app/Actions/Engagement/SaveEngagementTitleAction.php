<?php

namespace App\Actions\Engagement;

use App\Actions\Engagement\Concerns\LocksEngagementAdministrator;
use App\Actions\Engagement\Concerns\MakesEngagementRecords;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\EngagementBoard;
use App\Models\EngagementLadderStep;
use App\Models\EngagementMedal;
use App\Models\EngagementTitle;
use App\Models\EngagementTitleHolder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Makes and saves titles from Engagement → Titles (docs/admin/engagement.md,
 * "Titles"), the administrator read again under lock. A title starts as a
 * draft; once switched on, what unlocks it and its kind stay — members hold it
 * by them — and its name and status still change.
 */
final class SaveEngagementTitleAction
{
    use LocksEngagementAdministrator;
    use MakesEngagementRecords;

    public function create(User $admin): EngagementTitle
    {
        return DB::transaction(function () use ($admin): EngagementTitle {
            $this->lockAdministrator($admin);

            return self::madeWithFreeKey(EngagementTitle::class, 'New title', 'title', fn (string $key): EngagementTitle => EngagementTitle::query()->create([
                'key' => $key,
                'name' => 'New title',
                'unlock' => ['type' => EngagementTitle::BY_LEVEL, 'level' => 2],
                'kind' => EngagementTitle::PERMANENT,
                'status' => EngagementTitle::DRAFT,
                'position' => (int) EngagementTitle::query()->max('position') + 1,
            ]));
        });
    }

    /**
     * @param  array{name: string, status: string, kind: string, unlock: array<string, mixed>}  $values
     *
     * @throws CannotManageEngagementException
     */
    public function handle(User $admin, EngagementTitle $title, array $values): EngagementTitle
    {
        return DB::transaction(function () use ($admin, $title, $values): EngagementTitle {
            $this->lockAdministrator($admin);
            $current = EngagementTitle::query()->lockForUpdate()->find($title->id) ?? throw CannotManageEngagementException::because('The title is no longer there.');

            $locked = $current->status !== EngagementTitle::DRAFT;

            // A title switched on keeps what unlocks it as it is — a medal archived since or a board changed since
            // never stops it being renamed or archived — so only what may change is checked.
            if ($locked && ($values['kind'] !== $current->kind || self::comparable($values['unlock']) != self::comparable($current->unlock))) {
                throw CannotManageEngagementException::because('A title switched on keeps what unlocks it and its kind: members hold it by them. Make a new title to unlock it another way.');
            }

            try {
                $checked = $locked ? [...self::named($values), 'kind' => $current->kind, 'unlock' => $current->unlock] : self::checked($values);
            } catch (InvalidArgumentException $exception) {
                throw CannotManageEngagementException::because($exception->getMessage());
            }

            if ($locked && $checked['status'] === EngagementTitle::DRAFT) {
                throw CannotManageEngagementException::because('A title switched on stays active or archived: members hold it.');
            }

            $switchedOn = $current->status !== EngagementTitle::ACTIVE && $checked['status'] === EngagementTitle::ACTIVE;
            $archived = $current->status === EngagementTitle::ACTIVE && $checked['status'] === EngagementTitle::ARCHIVED;
            $current->fill($checked)->save();

            // A holder title archived is held by nobody: switched on again, it goes to the next winners, never back to
            // who held it before.
            if ($archived && $current->kind === EngagementTitle::HOLDER) {
                // Its holders' members first, then their holdings, as everything else that changes both takes them.
                $holders = EngagementTitleHolder::query()->where('title_id', $current->id)->whereNull('lost_at')->pluck('user_id');
                User::query()->whereKey($holders)->orderBy('id')->lockForUpdate()->pluck('id');
                EngagementTitleHolder::query()->where('title_id', $current->id)->whereNull('lost_at')->update(['lost_at' => now(), 'updated_at' => now()]);
                User::query()->where('shown_title_id', $current->id)->update(['shown_title_id' => null]);
            }

            // Switched on: the members who already meet it hold it now, without a word each.
            if ($switchedOn) {
                DB::afterCommit(fn () => app(GiveTitlesAction::class)->toThoseWhoMeet($current, CarbonImmutable::now()));
            }

            return $current;
        });
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private static function checked(array $values): array
    {
        $unlock = is_array($values['unlock'] ?? null) ? $values['unlock'] : [];
        $type = (string) ($unlock['type'] ?? '');
        $kind = (string) $values['kind'];
        ['name' => $name] = self::named($values);

        if (! in_array($kind, [EngagementTitle::PERMANENT, EngagementTitle::HOLDER], true)) {
            throw new InvalidArgumentException('A title is kept, or held by one at a time.');
        }

        $checked = match ($type) {
            EngagementTitle::BY_MEDAL => self::medal($unlock),
            EngagementTitle::BY_LEVEL => self::level($unlock),
            EngagementTitle::BY_PLACE => self::place($unlock),
            default => throw new InvalidArgumentException('Choose what unlocks it: a medal, a level or a place.'),
        };

        if ($kind === EngagementTitle::HOLDER && $type !== EngagementTitle::BY_PLACE) {
            throw new InvalidArgumentException('A title held by one at a time passes with a leaderboard’s places: unlock it by a place.');
        }

        return ['name' => $name, 'status' => $values['status'], 'kind' => $kind, 'unlock' => $checked];
    }

    /**
     * What may change on any title: its name and status.
     *
     * @param  array<string, mixed>  $values
     * @return array{name: string, status: string}
     *
     * @throws InvalidArgumentException
     */
    private static function named(array $values): array
    {
        $name = trim((string) $values['name']);

        if ($name === '' || mb_strlen($name) > 24) {
            throw new InvalidArgumentException('A title is 1 to 24 characters: it sits by a nickname.');
        }

        if (! in_array($values['status'], [EngagementTitle::DRAFT, EngagementTitle::ACTIVE, EngagementTitle::ARCHIVED], true)) {
            throw new InvalidArgumentException('A title is a draft, active or archived.');
        }

        return ['name' => $name, 'status' => (string) $values['status']];
    }

    /**
     * An unlock as it compares: its type and the fields of it, numbers as numbers.
     *
     * @return array<string, mixed>
     */
    private static function comparable(mixed $unlock): array
    {
        $unlock = is_array($unlock) ? $unlock : [];

        return array_map(fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, array_intersect_key($unlock, array_flip(['type', 'medal', 'tier', 'level', 'board', 'place'])));
    }

    /**
     * @param  array<string, mixed>  $unlock  as the form sent it, checked here
     * @return array{type: string, medal: string, tier: int}
     */
    private static function medal(array $unlock): array
    {
        $medal = EngagementMedal::query()->where('key', (string) ($unlock['medal'] ?? ''))->first();
        $tier = (int) ($unlock['tier'] ?? 0);

        if ($medal === null || $medal->status === EngagementMedal::ARCHIVED) {
            throw new InvalidArgumentException('Choose a medal that is not archived.');
        }

        if ($medal->type === EngagementMedal::TIERS ? $medal->tiers()->where('position', $tier)->doesntExist() && $tier !== 0 : $tier !== 0) {
            throw new InvalidArgumentException('That tier is not the medal’s.');
        }

        return ['type' => EngagementTitle::BY_MEDAL, 'medal' => $medal->key, 'tier' => $tier];
    }

    /**
     * @param  array<string, mixed>  $unlock  as the form sent it, checked here
     * @return array{type: string, level: int}
     */
    private static function level(array $unlock): array
    {
        $level = (int) ($unlock['level'] ?? 0);

        if (EngagementLadderStep::query()->ofTheSite()->where('position', $level)->doesntExist()) {
            throw new InvalidArgumentException('Choose one of the site’s levels.');
        }

        return ['type' => EngagementTitle::BY_LEVEL, 'level' => $level];
    }

    /**
     * @param  array<string, mixed>  $unlock  as the form sent it, checked here
     * @return array{type: string, board: string, place: int}
     */
    private static function place(array $unlock): array
    {
        $board = EngagementBoard::query()->where('key', (string) ($unlock['board'] ?? ''))->first();
        $place = (int) ($unlock['place'] ?? 0);

        // One whose periods close, and not archived: an archived board closes none.
        if ($board === null || $board->period === EngagementBoard::ALL || $board->status === EngagementBoard::ARCHIVED) {
            throw new InvalidArgumentException('Choose a leaderboard whose periods close, not archived.');
        }

        if ($place < 1 || $place > 100) {
            throw new InvalidArgumentException('A place is 1 to 100.');
        }

        return ['type' => EngagementTitle::BY_PLACE, 'board' => $board->key, 'place' => $place];
    }
}
