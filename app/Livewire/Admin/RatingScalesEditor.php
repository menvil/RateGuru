<?php

namespace App\Livewire\Admin;

use App\Actions\Rating\DeleteRatingScaleAction;
use App\Actions\Rating\SaveRatingScaleAction;
use App\Actions\Rating\SwitchRatingScaleAction;
use App\Actions\Rating\UpdateRatingGroupAction;
use App\Exceptions\Rating\InvalidRatingGroupConfigurationException;
use App\Exceptions\Rating\InvalidRatingScaleException;
use App\Filament\Resources\RatingGroups\RatingGroupResource;
use App\Filament\Support\ContentTranslationStatus;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingScale;
use App\Models\User;
use App\Queries\Rating\RatingVoteCountsQuery;
use App\Support\Geo\Countries;
use App\Support\Rating\RatingScaleLine;
use App\Support\Translations\ProjectContentSection;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * A question's regional scales on its admin page (docs/rating/configurable-voting.md,
 * "Regional scales"): the scales with their countries, votes and translations;
 * the drawer a scale is added or changed in, its bounds dragged over the
 * question's own answers; the map of how one vote reads in every scale; and
 * the question's results over every post, read in any scale.
 *
 * Everything is saved through the scale actions, under the question's lock;
 * the page around it is told (`rating-scales-changed`), since its own answers
 * can only be renamed while it has a scale.
 */
final class RatingScalesEditor extends Component
{
    #[Locked]
    public int $groupId = 0;

    /** The scale the drawer changes. */
    #[Locked]
    public ?int $scaleEditing = null;

    #[Locked]
    public bool $scaleCreating = false;

    public string $draftName = '';

    /** @var list<string> */
    public array $draftCountries = [];

    /** A country picked to add: added at once, and the field empties. */
    public string $countryToAdd = '';

    /** @var list<array{id: int|null, label: string, to: float|int|string}> left to right; the last ends at the question's own count */
    public array $draftOptions = [];

    public mixed $draftCount = 2;

    public bool $draftSame = false;

    public bool $draftActive = true;

    /** Whether the scale was switched on when the drawer opened: only a switch the admin moved is applied. */
    #[Locked]
    public bool $scaleWasActive = true;

    /** Remove is asked once before the scale goes. */
    #[Locked]
    public bool $confirmingRemove = false;

    /** The scale the results are read in: `own`, or a scale's id. */
    public string $resultsIn = 'own';

    /** Whether the question's own answers read the same in every language: saved as it is switched. */
    public bool $ownSame = false;

    private ?RatingGroup $loaded = null;

    public function mount(int $groupId): void
    {
        abort_unless(RatingGroupResource::canAccess(), 403);

        $this->groupId = $groupId;
        $group = $this->group();
        abort_if($group === null, 404);
        $this->ownSame = (bool) $group->same_in_every_language;
    }

    /** The question's own options changed on the page around it: their count and words are read again. */
    #[On('rating-options-changed')]
    public function optionsChanged(): void
    {
        $this->loaded = null;
    }

    // The drawer ------------------------------------------------------------------

    public function createScale(): void
    {
        $group = $this->group();
        $length = $group->lineLength();

        if ($length < RatingGroup::FEWEST_OPTIONS) {
            $this->toast('Give the question at least '.RatingGroup::FEWEST_OPTIONS.' active options of its own first: a scale lies over them.', 'info');

            return;
        }

        $this->closeScaleDrawer();
        $this->scaleCreating = true;
        $this->draftSame = (bool) $group->same_in_every_language;
        $this->draftCount = min($length, RatingGroup::MOST_OPTIONS);
        $this->draftOptions = self::evenly(array_fill(0, (int) $this->draftCount, ['id' => null, 'label' => '']), $length);
    }

    public function editScale(mixed $id = null): void
    {
        $scale = $this->findScale($id);

        if ($scale === null) {
            $this->refuseMissing();

            return;
        }

        $this->closeScaleDrawer();
        $this->scaleEditing = $scale->id;
        $this->draftName = $scale->name;
        $this->draftCountries = $scale->countries ?? [];
        $this->draftSame = $scale->same_in_every_language;
        $this->draftActive = $scale->is_active;
        $this->scaleWasActive = $scale->is_active;
        $this->draftOptions = $scale->currentOptions()
            ->map(fn (RatingOption $option): array => ['id' => $option->id, 'label' => $option->label, 'to' => (float) $option->range_to])
            ->values()
            ->all();
        $this->draftCount = count($this->draftOptions);
    }

    public function closeScaleDrawer(): void
    {
        $this->scaleEditing = null;
        $this->scaleCreating = false;
        $this->confirmingRemove = false;
        $this->draftName = '';
        $this->draftCountries = [];
        $this->countryToAdd = '';
        $this->draftOptions = [];
        $this->draftCount = 2;
        $this->draftSame = false;
        $this->draftActive = true;
        $this->scaleWasActive = true;
        $this->resetErrorBag();
    }

    /** A new number of options: the words kept where they were, the bounds split evenly again. */
    public function updatedDraftCount(): void
    {
        $count = is_numeric($this->draftCount) ? (int) $this->draftCount : count($this->draftOptions);
        $count = max(RatingGroup::FEWEST_OPTIONS, min(RatingGroup::MOST_OPTIONS, $count));
        $this->draftCount = $count;
        $options = array_slice($this->draftOptions, 0, $count);

        while (count($options) < $count) {
            $options[] = ['id' => null, 'label' => ''];
        }

        $this->draftOptions = self::evenly($options, $this->group()->lineLength());
    }

    public function splitEvenly(): void
    {
        $this->draftOptions = self::evenly($this->draftOptions, $this->group()->lineLength());
    }

    public function updatedCountryToAdd(): void
    {
        $code = strtoupper(trim($this->countryToAdd));
        $this->countryToAdd = '';

        if (Countries::has($code) && ! in_array($code, $this->draftCountries, true)) {
            $this->draftCountries[] = $code;
            $this->resetErrorBag('draftCountries');
        }
    }

    public function removeCountry(mixed $code = null): void
    {
        $this->draftCountries = array_values(array_filter($this->draftCountries, fn (string $country): bool => $country !== $code));
    }

    public function saveScale(): void
    {
        $group = $this->group();
        $scale = $this->scaleCreating ? null : $this->findScale($this->scaleEditing);

        if (! $this->scaleCreating && $scale === null) {
            $this->closeScaleDrawer();
            $this->refuseMissing();

            return;
        }

        $data = [
            'name' => $this->draftName,
            'countries' => $this->draftCountries,
            'same_in_every_language' => $this->draftSame,
            'options' => $this->draftOptions,
        ];

        // Only a switch the admin moved is applied: one another admin moved meanwhile stays as they left it.
        $switchedOn = $scale !== null && $this->draftActive && ! $this->scaleWasActive;
        $switchedOff = $scale !== null && ! $this->draftActive && $this->scaleWasActive;

        try {
            if ($scale !== null && ! $scale->is_active && ! $this->scaleWasActive) {
                // Turned off, it keeps its options as they were: switching it on is all the drawer may do.
                if ($switchedOn) {
                    app(SwitchRatingScaleAction::class)->handle($this->actor(), $scale, true);
                    $this->toast("{$scale->name} switched on");
                }

                $this->finish();

                return;
            }

            // Turning it off is all that is saved: a scale turned off keeps its options as they are, and a draft
            // the scale would refuse never stands in the way.
            if ($scale !== null && $switchedOff) {
                app(SwitchRatingScaleAction::class)->handle($this->actor(), $scale, false);
                $this->toast("{$scale->name} turned off");
                $this->finish();

                return;
            }

            $saved = app(SaveRatingScaleAction::class)->handle($this->actor(), $group, $scale, $data);
            $this->toast($scale === null ? "{$saved->name} added" : "{$saved->name} saved");
        } catch (InvalidRatingScaleException $exception) {
            $this->loaded = null;
            $this->addError('scale', $exception->getMessage());

            return;
        }

        $this->finish();
    }

    public function askToRemoveScale(): void
    {
        $this->confirmingRemove = true;
    }

    public function removeScale(): void
    {
        // Asked twice, on the server too: a call that skipped the question asks it.
        if (! $this->confirmingRemove) {
            $this->confirmingRemove = true;

            return;
        }

        $scale = $this->findScale($this->scaleEditing);

        if ($scale === null) {
            $this->closeScaleDrawer();
            $this->refuseMissing();

            return;
        }

        try {
            app(DeleteRatingScaleAction::class)->handle($this->actor(), $scale);
        } catch (InvalidRatingScaleException $exception) {
            $this->confirmingRemove = false;
            $this->addError('scale', $exception->getMessage());

            return;
        }

        $this->toast("{$scale->name} removed");
        $this->finish();
    }

    public function updatedOwnSame(): void
    {
        try {
            app(UpdateRatingGroupAction::class)->handle($this->actor(), $this->group(), ['same_in_every_language' => $this->ownSame]);
        } catch (InvalidRatingGroupConfigurationException $exception) {
            $this->ownSame = ! $this->ownSame;
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        $this->loaded = null;
        $this->toast($this->ownSame ? 'Own options read the same in every language' : 'Own options are translated in Translation Center');
    }

    public function render(): View
    {
        $group = $this->group();
        abort_if($group === null, 404);

        $totals = app(RatingVoteCountsQuery::class)->overEveryPost($group->id);
        $own = $group->currentOptions();
        $line = RatingScaleLine::forGroup($group);
        $scales = $group->scales;
        // Read once a render: the table, the map and the results all draw from them.
        $switchedOn = $group->currentScales();

        if ($this->resultsIn !== 'own' && ! $switchedOn->contains('id', (int) $this->resultsIn)) {
            $this->resultsIn = 'own';
        }

        return view('livewire.admin.rating-scales-editor', [
            'group' => $group,
            'length' => $own->count(),
            'own' => $own->map(fn (RatingOption $option): array => ['id' => $option->id, 'label' => $option->label])->all(),
            'rows' => $scales->map(fn (RatingScale $scale): array => $this->row($scale, $totals))->all(),
            'ownVotes' => self::votesOf($totals, $group->options),
            'ownTranslations' => $this->translations($group->same_in_every_language, $own),
            'map' => $this->map($own, $switchedOn),
            'results' => $this->results($group, $own, $switchedOn, $line, $totals),
            'drawer' => $this->drawer($group, $totals),
            'countries' => $this->countryChoices($group),
        ]);
    }

    // What the screen shows --------------------------------------------------------

    /**
     * @param  array<int, int>  $totals
     * @return array<string, mixed>
     */
    private function row(RatingScale $scale, array $totals): array
    {
        $current = $scale->currentOptions();
        $names = array_map(fn (string $code): string => Countries::name($code), $scale->countries ?? []);

        return [
            'id' => $scale->id,
            'name' => $scale->name,
            'countries' => count($names) > 3 ? implode(', ', array_slice($names, 0, 3)).' +'.(count($names) - 3) : implode(', ', $names),
            'options' => $current->count(),
            'votes' => self::votesOf($totals, $scale->options),
            'even' => self::isEven($current->map(fn (RatingOption $option): float => (float) $option->range_to)->values()->all()),
            'active' => $scale->is_active,
            'translations' => $this->translations($scale->same_in_every_language, $current, $scale->is_active),
        ];
    }

    /**
     * One line on the translations of a scale's words: needed in no language, complete, or missing somewhere,
     * with the way into Translation Center.
     *
     * @param  iterable<RatingOption>  $options
     * @return array{text: string, url: ?string}
     */
    private function translations(bool $same, iterable $options, bool $shown = true): array
    {
        if ($same) {
            return ['text' => 'Same in every language', 'url' => null];
        }

        if (! $shown) {
            return ['text' => 'Not asked while it is off', 'url' => null];
        }

        $status = app(ContentTranslationStatus::class);
        $units = [];
        $labels = [];

        foreach ($options as $option) {
            $units["rating_options:{$option->id}:label"] = $status->chips($option->label_translations);
            $labels["rating_options:{$option->id}:label"] = $option->label;
        }

        $missing = collect($units)->contains(fn (array $chips): bool => collect($chips)->contains(fn (array $chip): bool => $chip['value'] === null));

        return [
            'text' => $status->summary($units, fn (string $unit): string => '“'.($labels[$unit] ?? '').'”'),
            'url' => $units !== [] && $missing && $status->canTranslate() ? $status->translateUnitsUrl(ProjectContentSection::RatingOptions, $units) : null,
        ];
    }

    /**
     * Every scale visitors see, over the same line: what the map draws, each option with its stretch.
     *
     * @param  iterable<RatingOption>  $own
     * @param  iterable<RatingScale>  $scales
     * @return list<array{id: string, name: string, options: list<array{label: string, from: float, to: float}>}>
     */
    private function map(iterable $own, iterable $scales): array
    {
        $rows = [[
            'id' => 'own',
            'name' => 'Own options',
            'options' => collect($own)->values()->map(fn (RatingOption $option, int $index): array => ['label' => $option->label, 'from' => (float) $index, 'to' => (float) ($index + 1)])->all(),
        ]];

        foreach ($scales as $scale) {
            $rows[] = [
                'id' => (string) $scale->id,
                'name' => $scale->name,
                'options' => $scale->currentOptions()->map(fn (RatingOption $option): array => ['label' => $option->label, 'from' => (float) $option->range_from, 'to' => (float) $option->range_to])->values()->all(),
            ];
        }

        return $rows;
    }

    /**
     * The question's votes over every post, read in the scale picked: exact shares, the whole numbers the site
     * shows, their share; and where they were cast.
     *
     * @param  Collection<int, RatingOption>  $own  the question's current own options, in order
     * @param  Collection<int, RatingScale>  $switchedOn  its scales switched on
     * @param  array<int, int>  $totals
     * @return array<string, mixed>
     */
    private function results(RatingGroup $group, Collection $own, Collection $switchedOn, RatingScaleLine $line, array $totals): array
    {
        $scale = $this->resultsIn === 'own' ? null : $switchedOn->firstWhere('id', (int) $this->resultsIn);
        $options = $scale === null ? $own : $scale->currentOptions();
        $read = $line->results($totals, $options->modelKeys());
        $highest = max([1.0, ...array_column($read, 'exact')]);
        $from = [['name' => 'Own options', 'votes' => self::votesOf($totals, $group->options)]];

        foreach ($group->scales as $each) {
            $from[] = ['name' => $each->name.($each->is_active ? '' : ' (off)'), 'votes' => self::votesOf($totals, $each->options)];
        }

        return [
            'in' => $this->resultsIn,
            'views' => ['own' => 'Own options'] + $switchedOn->mapWithKeys(fn (RatingScale $each): array => [(string) $each->id => $each->name])->all(),
            'rows' => $options->map(fn (RatingOption $option): array => [
                'label' => $option->label,
                'exact' => $read[$option->id]['exact'],
                'count' => $read[$option->id]['count'],
                'percent' => $read[$option->id]['percent'],
                'bar' => round($read[$option->id]['exact'] / $highest * 100, 1),
            ])->all(),
            'people' => array_sum($totals),
            'from' => array_values(array_filter($from, fn (array $source): bool => $source['votes'] > 0)),
        ];
    }

    /**
     * What the drawer shows besides the draft: the scale as saved, its votes by option for the effect of moved
     * bounds, and whether it may be removed.
     *
     * @param  array<int, int>  $totals
     * @return array<string, mixed>|null
     */
    private function drawer(RatingGroup $group, array $totals): ?array
    {
        if (! $this->scaleCreating && $this->scaleEditing === null) {
            return null;
        }

        $scale = $this->scaleCreating ? null : $group->scales->firstWhere('id', $this->scaleEditing);

        if (! $this->scaleCreating && $scale === null) {
            return null;
        }

        $current = $scale?->currentOptions() ?? collect();
        $votes = $scale === null ? 0 : self::votesOf($totals, $scale->options);

        return [
            'scale' => $scale,
            'creating' => $scale === null,
            'off' => $scale !== null && ! $scale->is_active,
            'votes' => $votes,
            // An author's answer counts as much as a vote: a scale with either is turned off, never removed.
            'used' => $scale !== null && $scale->isInUse(),
            // Votes cast for each of its options now, and where those options lie: the effect of moved bounds.
            'cast' => $current->map(fn (RatingOption $option): array => ['id' => $option->id, 'from' => (float) $option->range_from, 'to' => (float) $option->range_to, 'votes' => $totals[$option->id] ?? 0])->values()->all(),
        ];
    }

    /**
     * The countries the drawer offers: those not in the draft, each with the scale switched on that has it.
     *
     * @return list<array{value: string, label: string, leading: string, meta?: string}>
     */
    private function countryChoices(RatingGroup $group): array
    {
        if (! $this->scaleCreating && $this->scaleEditing === null) {
            return [];
        }

        $takenBy = [];

        foreach ($group->currentScales() as $scale) {
            if ($scale->id === $this->scaleEditing) {
                continue;
            }

            foreach ($scale->countries ?? [] as $code) {
                $takenBy[$code] = $scale->name;
            }
        }

        $choices = [];

        foreach (Countries::all() as $code => $name) {
            if (in_array($code, $this->draftCountries, true)) {
                continue;
            }

            $choices[] = ['value' => $code, 'label' => $name, 'leading' => Countries::flag($code)] + (isset($takenBy[$code]) ? ['meta' => "in {$takenBy[$code]}"] : []);
        }

        return $choices;
    }

    // ------------------------------------------------------------------------------

    /**
     * @param  list<array{id: int|null, label: string}>  $options
     * @return list<array{id: int|null, label: string, to: float}>
     */
    private static function evenly(array $options, int $length): array
    {
        $count = max(1, count($options));

        return array_map(fn (array $option, int $index): array => [
            'id' => $option['id'],
            'label' => $option['label'],
            'to' => round($length * ($index + 1) / $count, 4),
        ], $options, array_keys($options));
    }

    /** @param  list<float>  $ends */
    private static function isEven(array $ends): bool
    {
        $count = count($ends);
        $length = $count === 0 ? 0.0 : (float) end($ends);

        foreach ($ends as $index => $end) {
            if (abs($end - $length * ($index + 1) / $count) > 0.001) {
                return false;
            }
        }

        return true;
    }

    private function finish(): void
    {
        $this->loaded = null;
        $this->closeScaleDrawer();
        $this->dispatch('rating-scales-changed');
    }

    private function group(): ?RatingGroup
    {
        return $this->loaded ??= RatingGroup::query()->with(['options', 'scales.options'])->find($this->groupId);
    }

    private function findScale(mixed $id): ?RatingScale
    {
        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;
        }

        return is_int($id) && $id > 0 ? $this->group()?->scales->firstWhere('id', $id) : null;
    }

    private function refuseMissing(): void
    {
        $this->loaded = null;
        $this->toast('That scale no longer exists.', 'error');
    }

    private function actor(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @param  array{label: string, event: string, params: array<string, mixed>}|null  $action */
    private function toast(string $message, string $tone = 'success', ?array $action = null): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: $tone, action: $action);
    }

    /**
     * Every vote cast for these options over every post: archived ones too, since their votes still count.
     *
     * @param  array<int, int>  $totals
     * @param  Collection<int, RatingOption>  $options
     */
    private static function votesOf(array $totals, Collection $options): int
    {
        return array_sum(array_intersect_key($totals, array_flip($options->modelKeys())));
    }
}
