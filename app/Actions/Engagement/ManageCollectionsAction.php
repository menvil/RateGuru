<?php

namespace App\Actions\Engagement;

use App\Actions\Engagement\Concerns\LocksEngagementAdministrator;
use App\Enums\EngagementFilter;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Livewire\Admin\EngagementConditionEditor;
use App\Models\EngagementCollection;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The collections medals are shown in on a profile (docs/admin/engagement.md,
 * "Medals"): made, renamed, put in order and deleted while empty, each with the
 * administrator read again under lock. A collection's key is made from its
 * first name and never changes: a medal earned records the key of its
 * collection, which a condition counts by.
 */
final class ManageCollectionsAction
{
    use LocksEngagementAdministrator;

    /** The longest a collection's name is. */
    public const int MOST_NAME = 40;

    public function create(User $admin, string $name): EngagementCollection
    {
        $name = self::name($name);

        // Two made at once take the next number each: a key taken meanwhile is tried past.
        for ($attempt = 0; ; $attempt++) {
            try {
                return $this->changing($admin, fn (): EngagementCollection => $this->createNamed($name, $attempt));
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 5) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * A key no collection has, nor ever had where a medal earned in it records it: a collection made again under an
     * old name never counts the medals of the one it replaces.
     */
    private function createNamed(string $name, int $skip): EngagementCollection
    {
        $base = Str::limit(Str::slug($name), 34, '') ?: 'collection';
        $key = $base;

        for ($number = 2; self::taken($key) || $skip-- > 0; $number++) {
            $key = $base.'-'.$number;
        }

        return EngagementCollection::query()->create(['key' => $key, 'name' => $name, 'position' => (int) EngagementCollection::query()->max('position') + 1]);
    }

    private static function taken(string $key): bool
    {
        return EngagementCollection::query()->where('key', $key)->exists()
            || EngagementFact::query()->where('signal', EngagementSignal::MedalEarned->value)->where('filters->'.EngagementFilter::Collection->value, $key)->exists();
    }

    public function rename(User $admin, EngagementCollection $collection, string $name): void
    {
        $name = self::name($name);

        $this->changing($admin, fn () => EngagementCollection::query()->whereKey($collection->id)->update(['name' => $name, 'updated_at' => now()]));
    }

    /** One place earlier (-1) or later (1), the one there taking its place; the order is made whole as it goes. */
    public function move(User $admin, EngagementCollection $collection, int $by): void
    {
        $this->changing($admin, function () use ($collection, $by): void {
            $ordered = EngagementCollection::query()->orderBy('position')->orderBy('id')->lockForUpdate()->get()->values();
            $at = $ordered->search(fn (EngagementCollection $each): bool => $each->id === $collection->id);
            $to = $at === false ? null : $at + ($by < 0 ? -1 : 1);

            if ($to === null || $to < 0 || $to >= $ordered->count()) {
                return;
            }

            $ids = $ordered->pluck('id')->all();
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];

            foreach ($ids as $position => $id) {
                EngagementCollection::query()->whereKey($id)->update(['position' => $position]);
            }
        });
    }

    /** Deletes a collection no medal is in. */
    public function delete(User $admin, EngagementCollection $collection): void
    {
        $this->changing($admin, function () use ($collection): void {
            $locked = EngagementCollection::query()->whereKey($collection->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            if (EngagementMedal::query()->where('collection_id', $locked->id)->exists()) {
                throw CannotManageEngagementException::because('Medals are in this collection: move them to another first.');
            }

            if (self::countedBy($locked->key) !== []) {
                throw CannotManageEngagementException::because('A medal’s condition counts the awards earned in this collection: change its condition first.');
            }

            $locked->delete();
        });
    }

    /**
     * The medals whose condition counts the medals earned in a collection, each with that row as it is stored — of the
     * medals given, where a caller asking about every collection read them once.
     *
     * @param  iterable<EngagementMedal>|null  $medals  the medals with a condition
     * @return list<array{medal: EngagementMedal, row: array<string, mixed>, index: int, match: string}>
     */
    public static function countedBy(string $key, ?iterable $medals = null): array
    {
        $counting = [];

        foreach ($medals ?? EngagementMedal::query()->whereNotNull('condition')->get() as $medal) {
            foreach ($medal->condition['rows'] ?? [] as $index => $row) {
                if (is_array($row) && ($row['signal'] ?? null) === EngagementSignal::MedalEarned->value && ($row['filters'][EngagementFilter::Collection->value] ?? null) === $key) {
                    $counting[] = ['medal' => $medal, 'row' => $row, 'index' => (int) $index, 'match' => (string) ($medal->condition['match'] ?? 'all')];
                }
            }
        }

        return $counting;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    private function changing(User $admin, callable $change): mixed
    {
        $result = DB::transaction(function () use ($admin, $change): mixed {
            $this->lockAdministrator($admin);

            return $change();
        });

        // The condition editor offers the collections by name.
        EngagementConditionEditor::forgetFilterValues();

        return $result;
    }

    private static function name(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > self::MOST_NAME) {
            throw ValidationException::withMessages(['collectionName' => 'A collection’s name is 1 to '.self::MOST_NAME.' characters.']);
        }

        return $name;
    }
}
