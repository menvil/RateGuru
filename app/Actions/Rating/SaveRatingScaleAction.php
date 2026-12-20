<?php

namespace App\Actions\Rating;

use App\Exceptions\Rating\InvalidRatingScaleException;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingScale;
use App\Models\User;
use App\Services\Rating\RatingGroupMutationLock;
use App\Support\Geo\Countries;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * Adds a regional scale to a question, or changes one switched on
 * (docs/rating/configurable-voting.md, "Regional scales"): its name, its
 * countries, whether its answers read the same in every language, and its
 * options — each with its words and where its stretch of the question's own
 * answers ends.
 *
 * Votes are never written again. With the same options, moved bounds move
 * the votes cast for them: what an answer means is put right. Where options
 * are added or taken away, an option with votes whose stretch moves is
 * archived with the stretch it had, and a new one with its words takes its
 * place: its votes stay where they were cast, shared between the options
 * now over them. An option with votes taken away is archived; one without
 * is deleted.
 */
final class SaveRatingScaleAction
{
    /** The narrowest stretch an option may have: one step of the bounds' handles. */
    public const float NARROWEST = 0.1;

    public function __construct(private readonly RatingGroupMutationLock $mutationLock) {}

    /**
     * @param  array<string, mixed>  $data  as the admin's form sends it, checked here: `name`; `countries`, a list of
     *                                      codes; `same_in_every_language`; and `options`, left to right, each an
     *                                      `id` (one of the scale's own, or none for a new option), its `label` and
     *                                      `to`, where its stretch ends — the last ends at the question's own count
     */
    public function handle(User $admin, RatingGroup $group, ?RatingScale $scale, array $data): RatingScale
    {
        if (! $admin->can('update', $group)) {
            throw new AuthorizationException('User is not allowed to change rating groups.');
        }

        return $this->mutationLock->run($group->getKey(), function (RatingGroup $lockedGroup) use ($scale, $data): RatingScale {
            $locked = $scale === null ? null : RatingScale::query()
                ->where('rating_group_id', $lockedGroup->id)
                ->lockForUpdate()
                ->find($scale->getKey());

            if ($scale !== null && $locked === null) {
                throw new InvalidRatingScaleException('This scale is gone: it was deleted since the page was opened.');
            }

            if ($locked !== null && ! $locked->is_active) {
                throw new InvalidRatingScaleException('A scale turned off keeps its options as they were. Switch it on to change it.');
            }

            $length = $lockedGroup->options()->active()->whereNull('archived_at')->count();

            if ($length < RatingGroup::FEWEST_OPTIONS || $length > RatingGroup::MOST_OPTIONS) {
                throw new InvalidRatingScaleException('The question needs between '.RatingGroup::FEWEST_OPTIONS.' and '.RatingGroup::MOST_OPTIONS.' options of its own before it can have a regional scale.');
            }

            $name = $this->name($lockedGroup, $locked, $data['name'] ?? '');
            $countries = $this->countries($lockedGroup, $locked, $data['countries'] ?? []);
            $options = $this->options($locked, $data['options'] ?? [], $length);

            $saved = $locked ?? new RatingScale([
                'rating_group_id' => $lockedGroup->id,
                'key' => $this->key($lockedGroup, $name),
                'is_active' => true,
                'sort_order' => (int) $lockedGroup->scales()->max('sort_order') + 10,
            ]);
            $saved->fill([
                'name' => $name,
                'countries' => $countries,
                'same_in_every_language' => (bool) ($data['same_in_every_language'] ?? false),
            ])->save();

            $this->writeOptions($saved, $options);

            return $saved->refresh()->load('options');
        });
    }

    private function name(RatingGroup $group, ?RatingScale $scale, mixed $name): string
    {
        $name = is_string($name) ? trim($name) : '';

        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidRatingScaleException('Give the scale a name of up to 120 characters.');
        }

        $taken = $group->scales()
            ->when($scale !== null, fn ($query) => $query->whereKeyNot($scale->id))
            ->pluck('name')
            ->contains(fn (string $other): bool => mb_strtolower($other) === mb_strtolower($name));

        if ($taken) {
            throw new InvalidRatingScaleException("The question has a scale named “{$name}” already.");
        }

        return $name;
    }

    /**
     * @return list<string>
     */
    private function countries(RatingGroup $group, ?RatingScale $scale, mixed $countries): array
    {
        $codes = collect(is_array($countries) ? $countries : [])
            ->map(fn (mixed $code): string => strtoupper(trim((string) $code)))
            ->unique()
            ->values();

        if ($codes->isEmpty()) {
            throw new InvalidRatingScaleException('Pick at least one country whose visitors see the scale.');
        }

        $unknown = $codes->reject(fn (string $code): bool => Countries::has($code));

        if ($unknown->isNotEmpty()) {
            throw new InvalidRatingScaleException('Unknown country codes: '.$unknown->implode(', ').'.');
        }

        // A country sees one scale of a question: those of its other scales switched on are not free.
        $taken = [];

        foreach ($group->scales()->active()->when($scale !== null, fn ($query) => $query->whereKeyNot($scale->id))->get() as $other) {
            foreach ($codes as $code) {
                if ($other->hasCountry($code)) {
                    $taken[] = Countries::name($code)." (in {$other->name})";
                }
            }
        }

        if ($taken !== []) {
            throw new InvalidRatingScaleException('A country sees one scale of a question. Already taken: '.implode(', ', $taken).'.');
        }

        return $codes->sort()->values()->all();
    }

    /**
     * The options asked for, checked: their words, their stretches end to end from 0 to the question's own
     * count, and the scale's own options they name.
     *
     * @return list<array{id: int|null, label: string, from: float, to: float}>
     */
    private function options(?RatingScale $scale, mixed $options, int $length): array
    {
        $options = array_values(is_array($options) ? $options : []);

        if (count($options) < RatingGroup::FEWEST_OPTIONS || count($options) > RatingGroup::MOST_OPTIONS) {
            throw new InvalidRatingScaleException('A scale has between '.RatingGroup::FEWEST_OPTIONS.' and '.RatingGroup::MOST_OPTIONS.' options.');
        }

        $current = $scale?->currentOptions()->keyBy('id') ?? collect();
        $checked = [];
        $labels = [];
        $ids = [];
        $from = 0.0;

        foreach ($options as $index => $option) {
            $option = is_array($option) ? $option : [];
            $label = is_scalar($option['label'] ?? null) ? trim((string) $option['label']) : '';
            $id = is_numeric($option['id'] ?? null) ? (int) $option['id'] : null;
            $to = $index === count($options) - 1 ? (float) $length : (is_numeric($option['to'] ?? null) ? round((float) $option['to'], 4) : 0.0);

            if ($label === '' || mb_strlen($label) > 120) {
                throw new InvalidRatingScaleException('Option '.($index + 1).' needs words of up to 120 characters.');
            }

            if (isset($labels[mb_strtolower($label)])) {
                throw new InvalidRatingScaleException("Two options read “{$label}”.");
            }

            if ($id !== null && (! $current->has($id) || isset($ids[$id]))) {
                throw new InvalidRatingScaleException('An option of the scale changed since the page was opened. Open it again.');
            }

            if ($to - $from < self::NARROWEST - 1e-9) {
                throw new InvalidRatingScaleException("“{$label}” needs a stretch of at least ".self::NARROWEST.' of an option of the question: move its bounds apart.');
            }

            $labels[mb_strtolower($label)] = true;

            if ($id !== null) {
                $ids[$id] = true;
            }

            $checked[] = ['id' => $id, 'label' => $label, 'from' => $from, 'to' => $to];
            $from = $to;
        }

        return $checked;
    }

    /** @param  list<array{id: int|null, label: string, from: float, to: float}>  $options */
    private function writeOptions(RatingScale $scale, array $options): void
    {
        $current = $scale->currentOptions()->keyBy('id');
        $named = array_filter(array_column($options, 'id'));
        // The same options as before, only moved or renamed: their votes move with them.
        $sameOptions = count($named) === count($options) && count($named) === $current->count();

        foreach ($current as $id => $option) {
            if (! in_array($id, $named, true)) {
                $this->retire($option);
            }
        }

        foreach ($options as $order => $asked) {
            $values = [
                'label' => $asked['label'],
                'range_from' => $asked['from'],
                'range_to' => $asked['to'],
                'sort_order' => $order,
            ];
            $option = $asked['id'] === null ? null : $current->get($asked['id']);

            if ($option === null) {
                $this->create($scale, $values);

                continue;
            }

            $moved = abs((float) $option->range_from - $asked['from']) > 1e-9 || abs((float) $option->range_to - $asked['to']) > 1e-9;

            if ($moved && ! $sameOptions && $option->isInUse()) {
                // Its votes keep the stretch they were cast in; the new option takes its words, translated as
                // they were, as a renamed option keeps its translations.
                $option->update(['is_active' => false, 'archived_at' => now()]);
                $this->create($scale, $values + [
                    'label_translations' => $option->label_translations,
                    'description' => $option->description,
                    'description_translations' => $option->description_translations,
                ]);

                continue;
            }

            $option->update($values);
        }
    }

    /** An option taken away: archived when someone answered with it, deleted when nobody did. */
    private function retire(RatingOption $option): void
    {
        if ($option->isInUse()) {
            $option->update(['is_active' => false, 'archived_at' => now()]);

            return;
        }

        $option->delete();
    }

    /** @param  array<string, mixed>  $values */
    private function create(RatingScale $scale, array $values): void
    {
        RatingOption::query()->create($values + [
            'rating_group_id' => $scale->rating_group_id,
            'rating_scale_id' => $scale->id,
            'key' => $scale->key.'_'.Str::lower(Str::random(8)),
            'is_active' => true,
        ]);
    }

    /** A key of the question's scales made from the name, its letters and digits joined by underscores. */
    private function key(RatingGroup $group, string $name): string
    {
        $base = Str::limit(Str::slug(Str::ascii($name), '_'), 60, '') ?: 'scale';
        $key = $base;

        for ($n = 2; $group->scales()->where('key', $key)->exists(); $n++) {
            $key = "{$base}_{$n}";
        }

        return $key;
    }
}
