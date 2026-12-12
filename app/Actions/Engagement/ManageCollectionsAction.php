<?php

namespace App\Actions\Engagement;

use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Livewire\Admin\EngagementConditionEditor;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\EngagementCollection;
use App\Models\EngagementMedal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
    use LocksActorForWrite;

    /** The longest a collection's name is. */
    public const int MOST_NAME = 40;

    public function create(User $admin, string $name): EngagementCollection
    {
        $name = self::name($name);

        return $this->changing($admin, function () use ($name): EngagementCollection {
            $base = Str::limit(Str::slug($name), 34, '') ?: 'collection';
            $key = $base;

            for ($number = 2; EngagementCollection::query()->where('key', $key)->exists(); $number++) {
                $key = $base.'-'.$number;
            }

            return EngagementCollection::query()->create(['key' => $key, 'name' => $name, 'position' => (int) EngagementCollection::query()->max('position') + 1]);
        });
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

            $locked->delete();
        });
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
            $locked = $this->lockActor($admin);

            if ($locked === null || ! Gate::forUser($locked)->allows('manage-engagement')) {
                throw CannotManageEngagementException::becauseUserIsNotAllowed();
            }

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
