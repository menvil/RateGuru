<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveEngagementMedalAction;
use App\Actions\Engagement\SetMedalArtAction;
use App\Enums\UserRole;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Exceptions\Engagement\MedalHistoryNotAskedException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Filament\Support\ContentTranslationStatus;
use App\Livewire\Admin\EngagementConditionEditor;
use App\Models\EngagementCollection;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementMedalTier;
use App\Models\User;
use App\Queries\Engagement\EngagementConditionPreviewQuery;
use App\Queries\Engagement\EngagementMedalAwardsQuery;
use App\Services\Media\Exceptions\ImageIngestException;
use App\Support\Media\MedalArtPresenter;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\ProjectTranslationUnit;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Engagement → Medals → one medal (docs/admin/engagement.md, "Medals"): its
 * texts and how it is given on General, its condition — in the condition
 * editor — and its tiers on Condition, drawn in Admin v2 and saved from the
 * top bar through SaveEngagementMedalAction.
 *
 * The draft is `data`; `saved` is what the server last saved, for the browser
 * to count unsaved changes. A medal members have keeps its key and the way it
 * is given: the fields say so and are read-only.
 */
final class EngagementMedalPage extends Page
{
    use ChangesEngagement;
    use WithFileUploads;

    public const array TABS = ['general' => 'General', 'condition' => 'Condition', 'artwork' => 'Artwork', 'preview' => 'Preview'];

    /** The least width and height of a medal's picture, in pixels: well past twice the largest size the site draws it at. */
    public const int LEAST_ART = 256;

    /** The tiers a new medal in tiers starts from: thresholds and XP, Bronze to Diamond. */
    private const array STARTING_TIERS = [[5, 10], [25, 25], [100, 50], [500, 100], [1000, 250]];

    protected string $view = 'filament.pages.engagement-medal';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'engagement/medals/{medal}';

    #[Locked]
    public int $medalId = 0;

    /** The open tab, in the address. Typed loosely: anything else opens the first. */
    #[Url(except: 'general')]
    public mixed $tab = 'general';

    /** @var array<string, mixed> the draft */
    public array $data = [];

    /** @var array<int|string, mixed> a picture chosen for the medal (0) or a tier (its position), stored at once */
    public array $artUploads = [];

    /** @var array<string, mixed> what is saved, as the draft holds it */
    #[Locked]
    public array $saved = [];

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'engagement.medal';
    }

    public function mount(string $medal): void
    {
        $found = EngagementMedal::query()->where('key', $medal)->first();

        // Opened by its id, as Translation Center links it: at its key's own address.
        if ($found === null && ctype_digit($medal)) {
            $byId = EngagementMedal::query()->find((int) $medal) ?? abort(404);
            $this->redirect(self::getUrl(['medal' => $byId->key]));

            return;
        }

        $found ??= abort(404);
        $this->medalId = (int) $found->id;
        $this->tab = array_key_exists((string) (is_string($this->tab) ? $this->tab : ''), self::TABS) ? $this->tab : 'general';
        $this->data = $this->saved = self::draft($found);
    }

    public function getTitle(): string
    {
        return $this->saved['name'] ?? 'Medal';
    }

    public function updatedTab(): void
    {
        $this->tab = is_string($this->tab) && array_key_exists($this->tab, self::TABS) ? $this->tab : 'general';
    }

    /** A medal in tiers starts from the five steps the brief suggests, where it has none yet. */
    public function updatedDataType(): void
    {
        if ($this->data['type'] === EngagementMedal::TIERS && count($this->data['tiers']) !== count(SaveEngagementMedalAction::TIERS)) {
            $this->data['tiers'] = array_map(fn (array $tier): array => ['threshold' => $tier[0], 'xp' => $tier[1]], self::STARTING_TIERS);
        }

        if ($this->data['type'] === EngagementMedal::REPEAT && $this->data['repeat'] === null) {
            $this->data['repeat'] = 'week';
        }

        // Tiers climb a condition: one given by hand only takes one again.
        if ($this->data['type'] === EngagementMedal::TIERS && $this->data['by_hand']) {
            $this->data['by_hand'] = false;
            $this->updatedDataByHand();
        }
    }

    /** By hand only, or by a condition again, starting from the one the editor holds. */
    public function updatedDataByHand(): void
    {
        if (! $this->data['by_hand'] && $this->data['condition'] === null) {
            $this->data['condition'] = EngagementConditionEditor::normalized([]);
        }
    }

    /** A picture chosen is stored at once — the medal's or a tier's — as a game's cover is. */
    public function updatedArtUploads(mixed $value, string $key): void
    {
        $tier = (int) $key;

        try {
            $this->validate(
                ["artUploads.{$key}" => ['required', File::image()->types(['jpg', 'jpeg', 'png', 'webp'])->max((int) config('uploads.images.max_kilobytes', 5120))->dimensions(Rule::dimensions()->minWidth(self::LEAST_ART)->minHeight(self::LEAST_ART))]],
                ["artUploads.{$key}.dimensions" => 'A medal’s picture is at least '.self::LEAST_ART.' × '.self::LEAST_ART.' pixels.'],
                ["artUploads.{$key}" => 'picture'],
            );
        } catch (ValidationException $exception) {
            $this->artUploads = [];

            throw $exception;
        }

        $file = $this->artUploads[$key] ?? null;
        $this->artUploads = [];
        $medal = EngagementMedal::query()->find($this->medalId);

        if ($medal === null || ! $file instanceof TemporaryUploadedFile) {
            return;
        }

        try {
            app(SetMedalArtAction::class)->handle($this->engagementAdmin(), $medal, $tier, $file);
        } catch (ImageIngestException $exception) {
            $this->addError("artUploads.{$key}", $exception->getMessage());

            return;
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        }

        $this->dispatch('rg-admin-toast', message: 'Picture saved.', tone: 'success');
    }

    public function removeArt(int $tier): void
    {
        $medal = EngagementMedal::query()->find($this->medalId);

        if ($medal === null) {
            return;
        }

        try {
            app(SetMedalArtAction::class)->remove($this->engagementAdmin(), $medal, $tier);
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        }

        $this->dispatch('rg-admin-toast', message: 'Picture removed: members see the placeholder.', tone: 'success');
    }

    #[On('discard-engagement-medal')]
    public function discard(): void
    {
        $this->data = $this->saved;
        $this->resetErrorBag();
    }

    #[On('save-engagement-medal')]
    public function save(): void
    {
        $this->data['name'] = trim((string) ($this->data['name'] ?? ''));
        $this->data['key'] = trim((string) ($this->data['key'] ?? ''));
        $this->data['description'] = trim((string) ($this->data['description'] ?? ''));
        $validated = $this->validate(...$this->validation())['data'];
        $medal = EngagementMedal::query()->find($this->medalId) ?? abort(404);
        $notAsked = false;

        try {
            $saved = app(SaveEngagementMedalAction::class)->handle($this->engagementAdmin(), $medal, [
                'name' => $validated['name'],
                'key' => $validated['key'],
                'description' => $validated['description'] === '' ? null : $validated['description'],
                'collection' => ($validated['collection'] ?? '') === '' ? null : $validated['collection'],
                'type' => $validated['type'],
                'repeat' => $validated['repeat'] ?? null,
                'xp' => (int) $validated['xp'],
                'hidden' => (bool) $validated['hidden'],
                'from' => $validated['available'] === 'period' ? $validated['from'] : null,
                'to' => $validated['available'] === 'period' ? $validated['to'] : null,
                'status' => $validated['status'],
                'condition' => $validated['by_hand'] ? null : $validated['condition'],
                'tiers' => array_map(fn (array $tier): array => ['threshold' => (int) $tier['threshold'], 'xp' => (int) $tier['xp']], array_values($validated['tiers'] ?? [])),
            ]);
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        } catch (MedalHistoryNotAskedException) {
            // Saved, but its history not asked for: shown as saved, and said so, as a save again asks anew.
            $saved = EngagementMedal::query()->findOrFail($this->medalId);
            $notAsked = true;
        }

        $keyChanged = $saved->key !== $this->saved['key'];
        $this->data = $this->saved = self::draft($saved);
        [$message, $tone] = $notAsked
            ? ["Saved {$saved->name}, but the members who already earn it could not be given it. Save it again to give it to them.", 'error']
            : ["Saved {$saved->name}.".($saved->status === EngagementMedal::ACTIVE ? ' Members who already earn it get it in the background.' : ''), 'success'];
        $this->dispatch('rg-admin-toast', message: $message, tone: $tone);

        if ($keyChanged) {
            // Its address is its key.
            $this->redirect(self::getUrl(['medal' => $saved->key]).($this->tab === 'general' ? '' : '?tab='.$this->tab));
        }
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $members = User::query()->where('role', UserRole::User->value)->whereNull('anonymized_at')->count();
        $awards = app(EngagementMedalAwardsQuery::class);
        $byTier = $this->data['type'] === EngagementMedal::TIERS ? $awards->membersByTier($this->medalId) : [];
        $have = $awards->membersOf($this->medalId);

        return [
            // Its footer is on General alone.
            'translations' => $this->tab === 'general' ? $this->translations() : null,
            'preview' => $this->tab === 'preview' ? $this->preview() : null,
            'art' => $this->tab === 'artwork' ? $this->art() : null,
            'members' => $members,
            'have' => $have,
            'byTier' => $byTier,
            'given' => EngagementMedalAward::query()->where('medal_id', $this->medalId)->exists(),
            'collections' => EngagementCollection::query()->orderBy('position')->pluck('name', 'key')->all(),
            'tierNames' => SaveEngagementMedalAction::TIERS,
        ];
    }

    /**
     * The pictures the medal has: its own, or each tier's for a medal in tiers — the address to draw each from, null
     * for the placeholder.
     *
     * @return list<array{tier: int, label: string, url: ?string, name: ?string}>
     */
    private function art(): array
    {
        $medal = EngagementMedal::query()->with(['artAsset.variants', 'tiers.artAsset.variants'])->find($this->medalId) ?? abort(404);
        $presenter = app(MedalArtPresenter::class);

        if ($medal->type !== EngagementMedal::TIERS) {
            return [['tier' => 0, 'label' => 'Medal', 'url' => $presenter->url($medal->artAsset), 'name' => $medal->artAsset?->original_filename]];
        }

        return array_values($medal->tiers->map(fn (EngagementMedalTier $tier): array => [
            'tier' => $tier->position,
            'label' => SaveEngagementMedalAction::TIERS[$tier->position - 1] ?? 'Tier '.$tier->position,
            'url' => $presenter->url($tier->artAsset),
            'name' => $tier->artAsset?->original_filename,
        ])->all());
    }

    /**
     * Who would have the medal were it switched on now, as saved — each tier for a medal in tiers — read as the
     * condition editor's preview reads it: an estimate, every member's days as UTC days. Nothing for a medal given by
     * hand only, nor one whose condition cannot be read.
     *
     * @return array{byHand: bool, rows: list<array{label: string, members: int}>, error: ?string}
     */
    private function preview(): array
    {
        $medal = EngagementMedal::query()->with('tiers')->find($this->medalId) ?? abort(404);

        if ($medal->byHand()) {
            return ['byHand' => true, 'rows' => [], 'error' => null];
        }

        $query = app(EngagementConditionPreviewQuery::class);
        $now = CarbonImmutable::now();

        // Out of its window, it gives nobody: who would have it is read once it opens.
        if (! $medal->openAt($now)) {
            return ['byHand' => false, 'rows' => [], 'error' => $medal->available_from !== null && $now->lessThan($medal->available_from)
                ? 'Its window opens on '.$medal->available_from->format('j M Y').': switched on, it gives nobody until then.'
                : 'Its window closed on '.$medal->available_to?->format('j M Y').': it gives nobody any more.'];
        }

        // Held a minute for the medal as saved: a toast or an error drawing the tab again reads nothing again.
        return Cache::remember('engagement.medal_preview.'.$medal->id.'.'.md5(json_encode([$medal->condition, $medal->type, $medal->tiers->pluck('threshold')], JSON_THROW_ON_ERROR)), 60, fn (): array => $this->previewRows($medal, $query, $now));
    }

    /** @return array{byHand: bool, rows: list<array{label: string, members: int}>, error: ?string} */
    private function previewRows(EngagementMedal $medal, EngagementConditionPreviewQuery $query, CarbonImmutable $now): array
    {
        try {
            $rows = $medal->type === EngagementMedal::TIERS
                ? array_values($medal->tiers->map(fn (EngagementMedalTier $tier): array => [
                    'label' => (SaveEngagementMedalAction::TIERS[$tier->position - 1] ?? 'Tier '.$tier->position).' · '.number_format($tier->threshold),
                    'members' => $query->matching($medal->conditionAt($tier->threshold), $now),
                ])->all())
                : [['label' => 'Would have it', 'members' => $query->matching($medal->parsedCondition() ?? throw new InvalidArgumentException('No condition.'), $now)]];
        } catch (InvalidArgumentException $exception) {
            return ['byHand' => false, 'rows' => [], 'error' => $exception->getMessage()];
        }

        return ['byHand' => false, 'rows' => $rows, 'error' => null];
    }

    /**
     * The medal's texts in the offered languages, as saved: “Translations: Русский complete · Deutsch missing the
     * description · to update in Українська.”, with Translation Center on the first missing and on the first to
     * update.
     *
     * @return array{text: string, translate: ?string, update: ?string}
     */
    private function translations(): array
    {
        $status = app(ContentTranslationStatus::class);

        if ($status->languages() === []) {
            return ['text' => $status->summary([], fn (string $unit): string => $unit), 'translate' => null, 'update' => null];
        }

        // Translation Center lists the medals members can see: one read of the medal, through it.
        $units = array_filter(
            app(ProjectTranslationCatalog::class)->findMany(["engagement_medals:{$this->medalId}:name", "engagement_medals:{$this->medalId}:description"]),
            fn (ProjectTranslationUnit $unit): bool => $unit->reference !== '',
        );

        if ($units === []) {
            return ['text' => 'Nobody sees this medal yet: its texts are translated in Translation Center once it is switched on.', 'translate' => null, 'update' => null];
        }

        $chips = array_map(fn (ProjectTranslationUnit $unit): array => $status->chips($unit->translations), $units);
        $outdated = $status->outdatedUnits(array_values($units));

        return [
            'text' => $status->summary($chips, fn (string $unit): string => Str::afterLast($unit, ':'), $outdated),
            'translate' => $status->canTranslate() ? $status->translateUnitsUrl(ProjectContentSection::EngagementMedals, $chips) : null,
            'update' => $status->canTranslate() ? $status->updateUrl(ProjectContentSection::EngagementMedals, $outdated) : null,
        ];
    }

    /**
     * The draft of what is stored.
     *
     * @return array<string, mixed>
     */
    private static function draft(EngagementMedal $medal): array
    {
        $medal->loadMissing(['tiers', 'collection']);

        return [
            'name' => $medal->name,
            'key' => $medal->key,
            'description' => (string) $medal->description,
            'collection' => $medal->collection->key ?? '',
            'type' => $medal->type,
            'repeat' => $medal->repeat,
            'xp' => $medal->xp,
            'hidden' => $medal->hidden,
            'available' => $medal->available_from !== null || $medal->available_to !== null ? 'period' : 'always',
            'from' => $medal->available_from?->utc()->format('Y-m-d'),
            'to' => $medal->available_to?->utc()->format('Y-m-d'),
            'status' => $medal->status,
            'by_hand' => $medal->byHand(),
            'condition' => $medal->condition === null ? null : EngagementConditionEditor::normalized($medal->condition),
            'tiers' => $medal->tiers->map(fn ($tier): array => ['threshold' => (int) $tier->threshold, 'xp' => (int) ($tier->xp ?? 0)])->values()->all(),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} */
    private function validation(): array
    {
        $tiers = $this->data['type'] === EngagementMedal::TIERS;
        $rules = [
            'data.name' => ['required', 'string', 'max:40'],
            // A new key is never a number alone: a medal's address by its id, as Translation Center links it, would read
            // as its key. One kept as it was stays, as a medal members have keeps its key.
            'data.key' => ['required', 'string', 'max:40', 'regex:/\A[a-z0-9_-]+\z/', ...($this->data['key'] === $this->saved['key'] ? [] : ['not_regex:/\A[0-9]+\z/'])],
            'data.description' => ['nullable', 'string', 'max:160'],
            // Every medal is in a collection: a profile shows medals by collection.
            'data.collection' => ['required', 'string', 'in:'.implode(',', EngagementCollection::query()->pluck('key')->all())],
            'data.type' => ['required', 'in:once,tiers,repeat'],
            'data.repeat' => [$this->data['type'] === EngagementMedal::REPEAT ? 'required' : 'nullable', 'in:week,month'],
            'data.xp' => ['required', 'integer', 'between:0,'.SaveEngagementMedalAction::MOST_XP],
            'data.hidden' => ['boolean'],
            'data.available' => ['required', 'in:always,period'],
            'data.from' => [$this->data['available'] === 'period' ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'data.to' => [$this->data['available'] === 'period' ? 'required' : 'nullable', 'date_format:Y-m-d', 'after_or_equal:data.from'],
            'data.status' => ['required', 'in:draft,active,archived'],
            'data.by_hand' => ['required', 'boolean'],
            'data.condition' => [$this->data['by_hand'] === true ? 'nullable' : 'required', 'array'],
            'data.tiers' => [$tiers ? 'required' : 'nullable', 'array'],
            'data.tiers.*.threshold' => [$tiers ? 'required' : 'nullable', 'integer', 'between:1,1000000'],
            'data.tiers.*.xp' => [$tiers ? 'required' : 'nullable', 'integer', 'between:0,'.SaveEngagementMedalAction::MOST_XP],
        ];
        $messages = [
            'data.name.required' => 'Give the medal a name.',
            'data.collection.*' => 'Put the medal in a collection: a profile shows medals by collection.',
            'data.name.max' => 'A name is 40 characters at most.',
            'data.key.regex' => 'A key is a-z, 0-9, _ and -.',
            'data.key.not_regex' => 'A key is not a number alone: it would read as another medal’s id.',
            'data.key.max' => 'A key is 40 characters at most.',
            'data.description.max' => 'A description is 160 characters at most.',
            'data.xp.*' => 'Enter a whole number from 0 to '.number_format(SaveEngagementMedalAction::MOST_XP).'.',
            'data.from.*' => 'Pick the first day.',
            'data.to.after_or_equal' => 'The last day is on or after the first.',
            'data.to.*' => 'Pick the last day.',
            'data.tiers.*.threshold.*' => 'Enter a whole number from 1 to 1,000,000.',
            'data.tiers.*.xp.*' => 'Enter a whole number from 0 to '.number_format(SaveEngagementMedalAction::MOST_XP).'.',
            'data.condition.*' => 'Build the condition, or give the medal by hand only.',
        ];

        return [$rules, $messages];
    }
}
