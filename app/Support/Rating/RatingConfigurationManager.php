<?php

namespace App\Support\Rating;

use App\Exceptions\Rating\InvalidRatingGroupConfigurationException;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The rating questions in use and their answers. Scoped: a page draws them
 * for the feed, its filters, every card and the drawer, and reads them once
 * — again for another request, or once a question or an answer is saved.
 */
class RatingConfigurationManager
{
    /** @var Collection<int, RatingGroup>|null */
    private ?Collection $active = null;

    /** The request the groups were read for: a test's next request reads them again, as a new one would. */
    private ?object $readFor = null;

    /**
     * @return Collection<int, RatingGroup>
     */
    public function activeGroups(): Collection
    {
        $request = app()->bound('request') ? app('request') : null;

        if ($this->active === null || $this->readFor !== $request) {
            $this->active = RatingGroup::query()
                ->active()
                // Every scale with every option it has had: a vote for an archived option, or one of a scale
                // turned off, is still read by its stretch (RatingScaleLine).
                ->with(['options' => $this->activeOptions(...), 'scales.options'])
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
            $this->readFor = $request;
        }

        // A list of its own for each caller; the groups themselves are shared.
        return new Collection($this->active->all());
    }

    /**
     * The questions as they are now, read past the request's copy: what a
     * write checks an answer against. An option archived since the page
     * read them is refused, not saved. The rest of the request then reads
     * this copy.
     *
     * @return Collection<int, RatingGroup>
     */
    public function freshActiveGroups(): Collection
    {
        $this->forget();

        return $this->activeGroups();
    }

    public function activeGroupByKey(string $key): ?RatingGroup
    {
        // Compared as the strings they are: a loose comparison would take "1" for "01".
        return $this->activeGroups()->first(fn (RatingGroup $group): bool => (string) $group->key === $key);
    }

    /** A question or an answer was saved or deleted: the next read is fresh. */
    public function forget(): void
    {
        $this->active = null;
        $this->readFor = null;
    }

    /**
     * @param  Collection<int, RatingGroup>|null  $groups
     * @return list<int>
     */
    public function allActiveOptionIds(?Collection $groups = null): array
    {
        return ($groups ?? $this->activeGroups())
            ->flatMap(fn (RatingGroup $group) => $group->options->pluck('id'))
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    public function validateGroupHasAllowedOptionCount(RatingGroup $group): void
    {
        $activeOptionCount = $group->options()->active()->count();

        if (! $group->holdsActiveOptions($activeOptionCount)) {
            throw new InvalidRatingGroupConfigurationException(
                "Rating group [{$group->key}] has {$activeOptionCount} active options; "
                .'expected between '.RatingGroup::FEWEST_OPTIONS.' and '.RatingGroup::MOST_OPTIONS.'.',
            );
        }
    }

    /** @param  HasMany<RatingOption, RatingGroup>  $query  a question's options, eager loaded */
    private function activeOptions(Relation $query): void
    {
        $query->getQuery()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}
