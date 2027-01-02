<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\ManageCollectionsAction;
use App\Actions\Engagement\ManageMedalsAction;
use App\Enums\UserRole;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementCollection;
use App\Models\EngagementMedal;
use App\Models\User;
use App\Queries\Engagement\EngagementMedalAwardsQuery;
use App\Support\Engagement\Conditions\ConditionRow;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Engagement → Medals (docs/admin/engagement.md, "Medals"): every medal, with
 * its collection, how it is given, its condition in words, how many members
 * have it and its status, drawn in Admin v2. The status tabs, the search over
 * the name and the key and the collection filter run in the browser over the
 * rows on the page, kept in the address (`?status=`, `?q=`, `?collection=`)
 * with replaceState. A row opens the medal's editor; Create medal makes a
 * draft and opens it.
 */
final class EngagementMedalsPage extends Page
{
    use ChangesEngagement;

    public const array STATUSES = ['all' => 'All', EngagementMedal::ACTIVE => 'Active', EngagementMedal::DRAFT => 'Draft', EngagementMedal::ARCHIVED => 'Archived'];

    protected string $view = 'filament.pages.engagement-medals';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::ENGAGEMENT;

    protected static ?string $navigationLabel = 'Medals';

    protected static ?string $title = 'Medals';

    protected static ?string $slug = 'engagement/medals';

    protected static ?int $navigationSort = 30;

    /** The status tab, the search and the collection the page opens with; the browser keeps them after. */
    #[Url(as: 'status')]
    public mixed $status = 'all';

    #[Url(as: 'q')]
    public mixed $query = '';

    #[Url(as: 'collection')]
    public mixed $collection = '';

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    /** The list's item stays the one in the navigation, and in the breadcrumb, on a medal's own page. */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), EngagementMedalPage::getRouteName()];
    }

    public function mount(): void
    {
        $this->status = is_string($this->status) && array_key_exists($this->status, self::STATUSES) ? $this->status : 'all';
        $this->query = is_string($this->query) ? mb_substr($this->query, 0, 100) : '';
        $this->collection = is_string($this->collection) && EngagementCollection::query()->where('key', $this->collection)->exists() ? $this->collection : '';
    }

    /** Whether the collections are open in their drawer, and whether anything in them changed since. */
    public bool $collectionsOpen = false;

    public bool $collectionsChanged = false;

    /** @var array<int, string> each collection's name as typed, by id */
    public array $collectionNames = [];

    public string $collectionName = '';

    public function openCollections(): void
    {
        $this->collectionsOpen = true;
        $this->collectionNames = EngagementCollection::query()->pluck('name', 'id')->all();
        $this->resetErrorBag();
    }

    /** Closed: the list is drawn again where a collection changed, as it filters in the browser. */
    public function closeCollections(): void
    {
        $this->collectionsOpen = false;

        // At the address the browser keeps — the tab, search and collection it filters by.
        if ($this->collectionsChanged) {
            $this->js('window.location.reload()');
        }
    }

    public function addCollection(): void
    {
        // Emptied once it is made: a name refused stays to be put right.
        if ($this->collecting(fn (User $admin) => app(ManageCollectionsAction::class)->create($admin, $this->collectionName))) {
            $this->collectionName = '';
        }
    }

    public function renameCollection(int $id): void
    {
        $collection = EngagementCollection::query()->find($id);

        if ($collection !== null && ($this->collectionNames[$id] ?? null) !== $collection->name) {
            $this->collecting(fn (User $admin) => app(ManageCollectionsAction::class)->rename($admin, $collection, (string) ($this->collectionNames[$id] ?? '')), "collectionNames.{$id}");
        }
    }

    public function moveCollection(int $id, int $by): void
    {
        $collection = EngagementCollection::query()->find($id);

        if ($collection !== null) {
            $this->collecting(fn (User $admin) => app(ManageCollectionsAction::class)->move($admin, $collection, $by));
        }
    }

    public function deleteCollection(int $id): void
    {
        $collection = EngagementCollection::query()->find($id);

        if ($collection !== null) {
            $this->collecting(fn (User $admin) => app(ManageCollectionsAction::class)->delete($admin, $collection));
        }
    }

    /**
     * A change to the collections, refused in a toast or on the field it came from — what an earlier try said cleared
     * first.
     *
     * @return bool whether the change was made
     */
    private function collecting(callable $change, string $field = 'collectionName'): bool
    {
        $this->resetErrorBag();

        try {
            $change($this->engagementAdmin());
        } catch (ValidationException $exception) {
            $this->addError($field, (string) collect($exception->errors())->flatten()->first());

            return false;
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return false;
        }

        $this->collectionsChanged = true;
        $this->collectionNames = EngagementCollection::query()->pluck('name', 'id')->all();

        return true;
    }

    /**
     * The collections in order, each with how many medals are in it and the medals whose condition counts the awards
     * earned in it: how many awards of all time they ask for — a tier or a week's medal each one — against how many
     * medals there are besides them; a medal in tiers, the threshold of each; or that it is an exclusion.
     *
     * @return list<array{id: int, key: string, medals: int, collectedBy: list<array{name: string, excludes: bool, tiers: list<int>|null, own: bool, needs: int|null}>}>
     */
    private function collections(): array
    {
        $medals = EngagementMedal::query()->with('tiers')->get(['id', 'collection_id', 'name', 'type', 'condition']);
        // The medals with a condition, for every collection at once.
        $conditioned = $medals->filter(fn (EngagementMedal $medal): bool => $medal->condition !== null);

        return array_values(EngagementCollection::query()->orderBy('position')->orderBy('id')->get()->map(function (EngagementCollection $collection) use ($medals, $conditioned): array {
            $counting = ManageCollectionsAction::countedBy($collection->key, $conditioned);
            $inIt = $medals->where('collection_id', $collection->id)->whereNotIn('id', array_map(fn (array $each): int => $each['medal']->id, $counting))->count();

            return [
                'id' => $collection->id,
                'key' => $collection->key,
                'medals' => $inIt,
                'collectedBy' => array_map(function (array $each) use ($collection): array {
                    $medal = $each['medal'];
                    $row = $each['row'];
                    $excludes = ConditionRow::flagOf($row['not'] ?? false) ?? false;
                    // The row a medal in tiers climbs, as the engine says which: each tier's threshold stands for its value.
                    $parsed = rescue(fn () => $medal->parsedCondition(), report: false);
                    $tiered = $medal->type === EngagementMedal::TIERS && $parsed !== null && EngagementMedal::tierRow($parsed) === $each['index'];

                    return [
                        'name' => $medal->name,
                        // A row of what must not be true: an exclusion, whatever it compares.
                        'excludes' => $excludes,
                        'tiers' => $tiered ? array_values($medal->tiers->pluck('threshold')->map(fn (mixed $threshold): int => (int) $threshold)->all()) : null,
                        // Its own tiers' awards count too, where it is in the collection it climbs.
                        'own' => $tiered && $medal->collection_id === $collection->id,
                        // "Earned by N awards" only where the row asks for at least N of all time, and the condition for
                        // all its rows.
                        'needs' => ! $excludes && ! $tiered && ($row['count'] ?? 'count') === 'count' && ($row['op'] ?? 'gte') === 'gte'
                            && ($row['period']['type'] ?? 'all') === 'all'
                            && ($each['match'] === 'all' || count($medal->condition['rows'] ?? []) === 1) ? (int) ($row['value'] ?? 0) : null,
                    ];
                }, $counting),
            ];
        })->all());
    }

    /** A new draft medal, opened in its editor. */
    #[On('create-medal')]
    public function create(): void
    {
        try {
            $medal = app(ManageMedalsAction::class)->create($this->engagementAdmin());
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        }

        $this->redirect(EngagementMedalPage::getUrl(['medal' => $medal->key]), navigate: false);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $awarded = app(EngagementMedalAwardsQuery::class)->membersByMedal();
        $members = User::query()->where('role', UserRole::User->value)->whereNull('anonymized_at')->count();
        $medals = EngagementMedal::query()->with(['collection', 'tiers'])
            ->leftJoin('engagement_collections', 'engagement_collections.id', '=', 'engagement_medals.collection_id')
            ->orderBy('engagement_collections.position')->orderBy('engagement_medals.id')
            ->select('engagement_medals.*')
            ->get();

        $rows = $medals->map(function (EngagementMedal $medal) use ($awarded, $members): array {
            $have = $awarded[$medal->id] ?? 0;

            return [
                'key' => $medal->key,
                'name' => $medal->name,
                'collection' => $medal->collection->key ?? '',
                'collectionName' => $medal->collection?->name,
                'type' => self::typeLabel($medal),
                'condition' => self::conditionText($medal),
                'tiers' => $medal->type === EngagementMedal::TIERS ? $medal->tiers->pluck('threshold')->map(fn (int $threshold): string => number_format($threshold))->join(' · ') : null,
                'waiting' => self::waiting($medal),
                'awarded' => $have,
                'share' => $members > 0 ? round($have * 100 / $members, 1) : 0.0,
                'status' => $medal->status,
                'href' => EngagementMedalPage::getUrl(['medal' => $medal->key]),
                'search' => mb_strtolower($medal->name.' '.$medal->key),
            ];
        })->all();

        return [
            'collectionRows' => $this->collectionsOpen ? $this->collections() : [],
            'rows' => $rows,
            'counts' => collect(self::STATUSES)->keys()->mapWithKeys(fn (string $status): array => [$status => $status === 'all' ? count($rows) : count(array_filter($rows, fn (array $row): bool => $row['status'] === $status))])->all(),
            'collections' => EngagementCollection::query()->orderBy('position')->get(['key', 'name'])->map(fn (EngagementCollection $collection): array => ['value' => $collection->key, 'label' => $collection->name])->all(),
            'members' => $members,
        ];
    }

    public static function typeLabel(EngagementMedal $medal): string
    {
        return match ($medal->type) {
            EngagementMedal::TIERS => $medal->tiers->count().' tiers',
            EngagementMedal::REPEAT => $medal->repeat === 'month' ? 'Each month' : 'Each week',
            default => 'Once',
        };
    }

    /** The condition in words — the first row of it, where a list has room for one — or how else it is given. */
    public static function conditionText(EngagementMedal $medal): string
    {
        try {
            $condition = $medal->parsedCondition();
        } catch (InvalidArgumentException) {
            return 'A condition that cannot be read';
        }

        if ($condition === null) {
            return 'Given by hand';
        }

        $first = collect($condition->rows)->first(fn (ConditionRow $row): bool => ! $row->not);

        return $first === null ? '' : $first->describe($medal->type === EngagementMedal::TIERS ? 'each tier’s threshold' : null);
    }

    /** Whether a signal its condition reads is not recorded yet: it can stay a draft, and cannot go live. */
    public static function waiting(EngagementMedal $medal): bool
    {
        try {
            return $medal->parsedCondition()?->readsUnrecorded() ?? false;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
