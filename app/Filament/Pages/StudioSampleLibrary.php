<?php

namespace App\Filament\Pages;

use App\Actions\Studio\DiscardStudioSampleImportAction;
use App\Actions\Studio\ExcludeStudioSampleAction;
use App\Actions\Studio\RequestStudioSampleImportAction;
use App\Actions\Studio\RestoreStudioSampleAction;
use App\Actions\Studio\SaveStudioSampleImportAction;
use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleImportStatus;
use App\Enums\StudioSampleKind;
use App\Exceptions\Studio\CannotManageStudioSamplesException;
use App\Exceptions\Studio\CannotRequestStudioSampleImportException;
use App\Filament\Resources\StudioPlans\StudioActionPlan;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\ListPageNumber;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Models\User;
use App\Queries\Studio\StudioSamplesQuery;
use App\Support\StudioAi\StudioSampleFile;
use App\Support\StudioAi\StudioSampleLabels;
use App\Support\StudioAi\StudioSamplePieces;
use App\Support\StudioAi\StudioSampleReader;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use UnitEnum;

/**
 * Content Studio's sample library in Admin v2: the real titles, descriptions,
 * comments and replies Content Studio's generation imitates, collected by an
 * administrator from any source (docs/architecture/studio-sample-library.md).
 *
 * Add samples, in the top bar, opens a drawer that takes several files at
 * once — JSON, HTML, CSV, text, Markdown or screenshots — and pasted text;
 * Read queues one import for each (RequestStudioSampleImportAction), and the
 * model reads and labels them. The page lists the imports with where each
 * stands, reading itself again every few seconds while one is being read.
 * Review opens an import's samples in a drawer, each ticked unless the
 * library already has it; Save keeps the ticked ones, Discard drops the
 * import — and stops one still being read — both asked first. Nothing
 * reaches the library before Save.
 *
 * The library itself: searched over the text, narrowed by kind, language and
 * intent, 25 a page; Remove from library takes a sample out, with Undo, and
 * the removed ones are listed apart, each with Restore. Its statistics follow
 * the filters. Every write goes through Content Studio's actions, which ask
 * again on the locked rows.
 */
final class StudioSampleLibrary extends Page
{
    use WithFileUploads;

    /** Seconds between reads while any import is being read. */
    public const POLL_SECONDS = 5;

    /** The most files one Read takes. */
    public const MOST_FILES = 20;

    /** The longest pasted text, in characters. */
    public const MOST_PASTED = 200_000;

    protected string $view = 'filament.pages.studio-sample-library';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::CONTENT_STUDIO;

    protected static ?string $navigationLabel = 'Sample library';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentDuplicate;

    protected static ?string $slug = 'studio-samples';

    // After the Action queue, before Personas.
    protected static ?int $navigationSort = 8;

    /** The search over the samples' text. */
    #[Url(except: '')]
    public mixed $q = '';

    /** A kind, or every kind. Typed loosely: whatever a link puts here reads as a filter. */
    #[Url(except: '')]
    public mixed $kind = '';

    /** A language code the library holds, or every language. */
    #[Url(except: '')]
    public mixed $language = '';

    /** An intent, or every one. */
    #[Url(except: '')]
    public mixed $intent = '';

    /** The library, or — `removed` — the samples removed from it. */
    #[Url(except: '')]
    public mixed $show = '';

    #[Url(as: 'page', except: 1)]
    public mixed $pageNumber = 1;

    /** Whether the Add samples drawer is open. */
    #[Locked]
    public bool $adding = false;

    /** @var array<int|string, mixed> the files chosen in the drawer, still to be read */
    public array $files = [];

    /** @var array<int|string, mixed> files just picked or dropped, taken into as they arrive */
    public array $incoming = [];

    public string $pasted = '';

    /**
     * What the last Read did not take, and why, said by the drop zone.
     *
     * @var list<array{name: string, message: string}>
     */
    #[Locked]
    public array $refused = [];

    /** The import open in the review drawer. */
    #[Locked]
    public ?int $reviewing = null;

    /** @var array<int|string, mixed> the reviewed import's samples ticked to keep, by id */
    public array $ticked = [];

    /**
     * The confirmation on screen: Save of the reviewed import, or Discard of one.
     *
     * @var array{what: 'save'|'discard', importId: int}|null
     */
    #[Locked]
    public ?array $confirming = null;

    public static function canAccess(): bool
    {
        return Gate::allows('manage-studio-plans');
    }

    public function getTitle(): string
    {
        return 'Sample library';
    }

    public function mount(): void
    {
        $this->normalize();
    }

    /** A new search or filter starts again from the first page. */
    public function updated(string $property): void
    {
        if (in_array($property, ['q', 'kind', 'language', 'intent', 'show'], true)) {
            $this->pageNumber = 1;
        }

        $this->normalize();
    }

    public function goToPage(mixed $page): void
    {
        $this->pageNumber = ListPageNumber::from($page);
    }

    public function clearFilters(): void
    {
        $this->q = '';
        $this->kind = '';
        $this->language = '';
        $this->intent = '';
        $this->pageNumber = 1;
    }

    /** Reads the page again; the imports being read move on their own. */
    public function refreshImports(): void {}

    #[On('add-studio-samples')]
    public function addSamples(): void
    {
        $this->adding = true;
        $this->refused = [];
        $this->resetErrorBag();
    }

    public function closeAdding(): void
    {
        $this->forgetFiles();
        $this->incoming = [];
        $this->adding = false;
        $this->pasted = '';
        $this->refused = [];
        $this->resetErrorBag();
    }

    /**
     * Files picked or dropped join those chosen, once each is told by its
     * name and size to be one the library reads; one that is not is said by
     * the drop zone and goes no further.
     */
    public function updatedIncoming(): void
    {
        $this->refused = [];
        $this->resetErrorBag('files');

        foreach ($this->incoming as $upload) {
            if (! $upload instanceof TemporaryUploadedFile) {
                continue;
            }

            // An upload that finished after the drawer was closed is no file to read.
            if (! $this->adding) {
                $upload->delete();

                continue;
            }

            $name = (string) $upload->getClientOriginalName();
            $problem = StudioSampleFile::precheck($name, (int) $upload->getSize());

            if ($problem === null && count($this->files) >= self::MOST_FILES) {
                $this->refused[] = ['name' => $name, 'message' => 'Read at most '.self::MOST_FILES.' files at a time. Read these first, then add more.'];
                $upload->delete();

                continue;
            }

            if ($problem !== null) {
                $this->refused[] = ['name' => $name, 'message' => $problem->message()];
                $upload->delete();

                continue;
            }

            $this->files[] = $upload;
        }

        $this->incoming = [];
    }

    public function removeFile(mixed $key): void
    {
        $file = is_int($key) || is_string($key) ? ($this->files[$key] ?? null) : null;

        if ($file instanceof TemporaryUploadedFile) {
            $file->delete();
        }

        if (is_int($key) || is_string($key)) {
            unset($this->files[$key]);
        }

        $this->files = array_values($this->files);
    }

    /**
     * Read: one import queued for each file and for the pasted text. What is
     * not taken — an empty file, one too large, of a kind the library does not
     * read — is said by the drop zone, file by file; what is taken leaves the
     * drawer, which closes once nothing is left in it.
     */
    public function read(): void
    {
        $admin = $this->admin();
        $this->resetErrorBag();

        $uploads = array_values(array_filter($this->files, fn (mixed $file): bool => $file instanceof TemporaryUploadedFile));
        $pasted = mb_substr($this->pasted, 0, self::MOST_PASTED + 1);

        if ($uploads === [] && trim($pasted) === '') {
            $this->addError('files', 'Choose a file, or paste some text, first.');

            return;
        }

        if (count($uploads) > self::MOST_FILES) {
            $this->addError('files', 'Read at most '.self::MOST_FILES.' files at a time.');

            return;
        }

        if (mb_strlen($pasted) > self::MOST_PASTED) {
            $this->addError('pasted', 'The pasted text is too long. Save it as a file and upload that instead.');

            return;
        }

        $queued = 0;
        // Files refused as they were picked stay said, beside any refused now.
        $refused = $this->refused;

        try {
            foreach ($uploads as $upload) {
                $name = (string) $upload->getClientOriginalName();
                $file = StudioSampleFile::fromUpload($upload);
                // Read whole or refused, the temporary upload has done its part.
                $upload->delete();
                $refusal = $this->queue($admin, $file);

                if ($refusal === null) {
                    $queued++;
                } else {
                    $refused[] = ['name' => $name, 'message' => $refusal];
                }
            }

            $this->files = [];

            if (trim($pasted) !== '') {
                $refusal = $this->queue($admin, StudioSampleFile::pasted($pasted));

                if ($refusal === null) {
                    $queued++;
                    $this->pasted = '';
                } else {
                    $refused[] = ['name' => StudioSampleImport::PASTED_TEXT, 'message' => $refusal];
                }
            }
        } catch (CannotManageStudioSamplesException) {
            $this->forgetFiles();
            $this->adding = false;
            $this->dispatch('rg-admin-toast', message: 'You can’t manage Content Studio any more, so nothing was read.', tone: 'error');

            return;
        }

        if ($queued > 0) {
            $this->dispatch('rg-admin-toast', message: $queued.' '.Str::plural('import', $queued).' queued for reading', tone: 'success');
        }

        // What was not taken stays, said by the drop zone; once all of it was, the drawer closes.
        $this->refused = $refused;
        $this->adding = $refused !== [];
    }

    /** Review: the import's samples in the drawer, each ticked unless the library already has it. */
    public function review(mixed $id): void
    {
        $import = is_numeric($id) ? StudioSampleImport::query()->find((int) $id) : null;

        if ($import === null || $import->status !== StudioSampleImportStatus::Review) {
            $this->dispatch('rg-admin-toast', message: 'This import has nothing to review now. The list shows it as it is.', tone: 'error');

            return;
        }

        $review = app(StudioSamplesQuery::class)->review($import->id);

        $this->reviewing = $import->id;
        $this->ticked = $review['samples']
            ->reject(fn (StudioSample $sample): bool => isset($review['inLibrary'][$sample->id]))
            ->map(fn (StudioSample $sample): string => (string) $sample->id)
            ->values()
            ->all();
    }

    public function closeReview(): void
    {
        $this->reviewing = null;
        $this->ticked = [];
        $this->confirming = null;
    }

    public function tickAll(): void
    {
        if ($this->reviewing !== null) {
            $this->ticked = app(StudioSamplesQuery::class)->review($this->reviewing)['samples']
                ->map(fn (StudioSample $sample): string => (string) $sample->id)
                ->values()
                ->all();
        }
    }

    public function tickNone(): void
    {
        $this->ticked = [];
    }

    public function askToSave(): void
    {
        $this->confirming = $this->reviewing !== null ? ['what' => 'save', 'importId' => $this->reviewing] : null;
    }

    public function askToDiscard(mixed $id): void
    {
        $this->confirming = is_numeric($id) ? ['what' => 'discard', 'importId' => (int) $id] : null;
    }

    public function closeConfirmation(): void
    {
        $this->confirming = null;
    }

    /** Save, as confirmed: the ticked samples join the library. */
    public function save(): void
    {
        $id = $this->confirming !== null && $this->confirming['what'] === 'save' ? $this->confirming['importId'] : null;
        $this->confirming = null;

        if ($id === null) {
            return;
        }

        try {
            $saved = app(SaveStudioSampleImportAction::class)->handle($this->admin(), $id, $this->ticked);
        } catch (CannotManageStudioSamplesException $exception) {
            $this->closeReview();
            $this->dispatch('rg-admin-toast', message: self::refusal($exception), tone: 'error');

            return;
        }

        $this->closeReview();
        $this->dispatch('rg-admin-toast', message: self::savedMessage($saved), tone: 'success');
    }

    /** Discard, as confirmed: nothing of the import joins the library. */
    public function discard(): void
    {
        $id = $this->confirming !== null && $this->confirming['what'] === 'discard' ? $this->confirming['importId'] : null;
        $this->confirming = null;

        if ($id === null) {
            return;
        }

        try {
            app(DiscardStudioSampleImportAction::class)->handle($this->admin(), $id);
        } catch (CannotManageStudioSamplesException $exception) {
            $this->dispatch('rg-admin-toast', message: self::refusal($exception), tone: 'error');

            return;
        }

        if ($this->reviewing === $id) {
            $this->closeReview();
        }

        $this->dispatch('rg-admin-toast', message: 'Import discarded. Nothing of it was added to the library.', tone: 'success');
    }

    /** Remove from library, with Undo. */
    public function removeSample(mixed $id): void
    {
        if (! is_numeric($id)) {
            return;
        }

        try {
            app(ExcludeStudioSampleAction::class)->handle($this->admin(), (int) $id);
        } catch (CannotManageStudioSamplesException $exception) {
            $this->dispatch('rg-admin-toast', message: self::refusal($exception), tone: 'error');

            return;
        }

        $this->dispatch('rg-admin-toast', message: 'Sample removed from the library', tone: 'success', action: ['label' => 'Undo', 'event' => 'restore-studio-sample', 'params' => ['id' => (int) $id]]);
    }

    #[On('restore-studio-sample')]
    public function restoreSample(mixed $id): void
    {
        if (! is_numeric($id)) {
            return;
        }

        try {
            app(RestoreStudioSampleAction::class)->handle($this->admin(), (int) $id);
        } catch (CannotManageStudioSamplesException $exception) {
            $this->dispatch('rg-admin-toast', message: self::refusal($exception), tone: 'error');

            return;
        }

        $this->dispatch('rg-admin-toast', message: 'Sample restored to the library', tone: 'success');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $query = app(StudioSamplesQuery::class);
        $now = CarbonImmutable::now();
        $kind = StudioSampleKind::tryFrom((string) $this->kind);
        $language = $this->language !== '' ? (string) $this->language : null;
        $intent = $this->intent !== '' ? (string) $this->intent : null;
        $removed = $this->show === 'removed';
        $paginator = $query->paginate((string) $this->q, $kind, $language, $intent, $removed, (int) $this->pageNumber);

        // A page past the end shows the last one there is instead, and says so in the address.
        if ($paginator->currentPage() > $paginator->lastPage()) {
            $this->pageNumber = $paginator->lastPage();
            $paginator = $query->paginate((string) $this->q, $kind, $language, $intent, $removed, $this->pageNumber);
        }

        $imports = $query->imports();
        $languages = $query->languages();
        $stats = $query->headerStats();
        // A read of the whole library: kept for a minute, and read again once it changes — not on every poll.
        $statistics = $query->cachedStatsByKind($language, $intent !== null ? [$intent] : [], $kind !== null ? [$kind] : null, (string) $this->q, $removed);

        return [
            'stats' => array_map(fn (int $count): string => number_format($count), $stats),
            'configured' => app(StudioSampleReader::class)->isConfigured(),
            'imports' => $imports->map(fn (StudioSampleImport $import): array => self::importRow($import, $now))->all(),
            // Read again only while something moves: an import waiting or reading, and not given up as lost.
            'polling' => $imports->contains(fn (StudioSampleImport $import): bool => $import->isUnderway($now)),
            'kinds' => [
                ['value' => '', 'label' => 'All kinds', 'trigger' => 'All'],
                ...array_map(fn (StudioSampleKind $case): array => ['value' => $case->value, 'label' => $case->pluralLabel()], StudioSampleKind::cases()),
            ],
            'languages' => [
                ['value' => '', 'label' => 'All languages', 'trigger' => 'All'],
                ...array_map(fn (string $code, int $count): array => ['value' => $code, 'label' => Str::upper($code), 'count' => number_format($count)], array_keys($languages), $languages),
            ],
            'intents' => [
                ['value' => '', 'label' => 'All intents', 'trigger' => 'All'],
                ...array_map(fn (string $value): array => ['value' => $value, 'label' => StudioSampleLabels::label($value)], StudioSampleLabels::INTENTS),
            ],
            'shows' => [
                ['value' => '', 'label' => 'In the library', 'trigger' => 'In the library'],
                ['value' => 'removed', 'label' => 'Removed from the library', 'trigger' => 'Removed'],
            ],
            'kindName' => $kind?->pluralLabel(),
            'languageName' => $language !== null ? Str::upper($language) : null,
            'intentName' => $intent !== null ? StudioSampleLabels::label($intent) : null,
            'removed' => $removed,
            'paginator' => $paginator,
            'rows' => array_map(fn (StudioSample $sample): array => self::sampleRow($sample), $paginator->items()),
            'filtered' => trim((string) $this->q) !== '' || $kind !== null || $language !== null || $intent !== null,
            'empty' => (int) $stats['samples'] === 0 && ! $removed,
            'statistics' => self::statistics($statistics),
            'maxFileSize' => Number::fileSize(StudioSampleFile::maxBytes()),
            'accept' => StudioSampleFile::accept(),
            'budgets' => [
                'json' => Number::fileSize(StudioSamplePieces::budgetForType('application/json')),
                'text' => Number::fileSize(StudioSamplePieces::budgetForType('text/plain')),
            ],
            'chosen' => array_values(array_map(
                fn (TemporaryUploadedFile $file): array => ['name' => (string) $file->getClientOriginalName(), 'size' => Number::fileSize((int) $file->getSize())],
                array_filter($this->files, fn (mixed $file): bool => $file instanceof TemporaryUploadedFile),
            )),
            'review' => $this->reviewing !== null ? $this->reviewData($this->reviewing) : null,
            'confirmation' => $this->confirmationData(),
        ];
    }

    /**
     * Queues one file.
     *
     * @return string|null why it was not taken, for the drop zone to say; null once it is queued
     *
     * @throws CannotManageStudioSamplesException when the administrator may no longer manage Content Studio
     */
    private function queue(User $admin, StudioSampleFile|StudioSampleImportError $file): ?string
    {
        if ($file instanceof StudioSampleImportError) {
            return $file->message();
        }

        try {
            $import = app(RequestStudioSampleImportAction::class)->handle($admin, $file);
        } catch (CannotRequestStudioSampleImportException $exception) {
            return $exception->error->message();
        }

        // Written, but the queue would not take its job: it failed at once, and is listed as such.
        if ($import->status === StudioSampleImportStatus::Failed) {
            return ($import->error_code ?? StudioSampleImportError::UnexpectedFailure)->message();
        }

        return null;
    }

    private function forgetFiles(): void
    {
        foreach ($this->files as $file) {
            if ($file instanceof TemporaryUploadedFile) {
                $file->delete();
            }
        }

        $this->files = [];
    }

    /**
     * The review drawer's import and samples — or, once it has been decided
     * or is gone meanwhile, that there is nothing left to review.
     *
     * @return array<string, mixed>
     */
    private function reviewData(int $importId): array
    {
        $import = StudioSampleImport::query()->find($importId);

        if ($import === null || $import->status !== StudioSampleImportStatus::Review) {
            return ['gone' => true, 'name' => $import->source_name ?? 'This import', 'samples' => [], 'ids' => []];
        }

        $review = app(StudioSamplesQuery::class)->review($import->id);
        $labels = $review['samples']->mapWithKeys(fn (StudioSample $sample): array => [$sample->id => $sample->kind->label()]);
        $positions = $review['samples']->pluck('id')->flip();

        return [
            'gone' => false,
            'id' => $import->id,
            'name' => $import->source_name,
            'found' => $review['samples']->count(),
            'duplicates' => count($review['inLibrary']),
            'ids' => $review['samples']->map(fn (StudioSample $sample): string => (string) $sample->id)->values()->all(),
            'samples' => $review['samples']->map(fn (StudioSample $sample): array => [
                'id' => $sample->id,
                'kind' => $sample->kind->label(),
                'text' => $sample->text,
                'language' => Str::upper($sample->language),
                'labels' => self::labels($sample),
                'inLibrary' => isset($review['inLibrary'][$sample->id]),
                'replyTo' => $sample->reply_to_sample_id !== null && isset($positions[$sample->reply_to_sample_id])
                    ? ($labels[$sample->reply_to_sample_id] ?? 'Sample').' '.($positions[$sample->reply_to_sample_id] + 1)
                    : null,
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function confirmationData(): ?array
    {
        $what = $this->confirming['what'] ?? null;
        $import = $this->confirming !== null ? StudioSampleImport::query()->find($this->confirming['importId']) : null;

        if ($import === null) {
            return null;
        }

        $samples = StudioSample::query()->where('studio_sample_import_id', $import->id)->count();
        $ticked = $what === 'save' ? count(array_unique(array_filter($this->ticked, is_numeric(...)))) : 0;

        return [
            'what' => $what,
            'id' => $import->id,
            'name' => $import->source_name,
            'samples' => $samples,
            'ticked' => $ticked,
            'reading' => $import->status->isInProgress(),
        ];
    }

    /**
     * One import as its row shows it.
     *
     * @return array<string, mixed>
     */
    private static function importRow(StudioSampleImport $import, CarbonImmutable $now): array
    {
        $stale = $import->isStale($now);
        $by = $import->createdBy;

        return [
            'id' => $import->id,
            'name' => $import->source_name,
            'icon' => str_starts_with($import->source_mime, 'image/') ? 'file-image' : ($import->source_name === StudioSampleImport::PASTED_TEXT ? 'text' : 'file'),
            'type' => self::typeName($import->source_mime),
            'state' => $stale ? ['label' => 'Stalled', 'tone' => 'warning', 'dot' => false] : self::state($import->status),
            'note' => match (true) {
                $stale => 'Nothing has moved for a while: its next part waits behind a long queue, or no worker is reading it. Discard it to stop it.',
                $import->status === StudioSampleImportStatus::Queued => 'Waiting for a worker · '.$import->pieces_total.' '.Str::plural('piece', $import->pieces_total),
                $import->status === StudioSampleImportStatus::Reading => 'Read '.$import->pieces_done.' of '.$import->pieces_total.' '.Str::plural('piece', $import->pieces_total),
                $import->status === StudioSampleImportStatus::Review => number_format($import->found_count).' '.Str::plural('sample', $import->found_count).' found',
                $import->status === StudioSampleImportStatus::Saved => number_format($import->kept_count).' of '.number_format($import->found_count).' kept',
                $import->status === StudioSampleImportStatus::Discarded => 'Nothing kept',
                default => ($import->error_code ?? StudioSampleImportError::UnexpectedFailure)->message(),
            },
            'failed' => $import->status === StudioSampleImportStatus::Failed,
            'requested' => StudioActionPlan::at($import->requested_at),
            'by' => $by !== null && ! $by->isTombstoned() ? (string) ($by->display_name ?: ($by->name ?: $by->username)) : User::TOMBSTONE_DISPLAY_NAME,
            'canReview' => $import->status === StudioSampleImportStatus::Review,
            'canDiscard' => $import->isDiscardable(),
        ];
    }

    /**
     * One sample as its row shows it.
     *
     * @return array<string, mixed>
     */
    private static function sampleRow(StudioSample $sample): array
    {
        return [
            'id' => $sample->id,
            'text' => $sample->text,
            'kind' => $sample->kind->label(),
            'language' => Str::upper($sample->language),
            'labels' => self::labels($sample),
            'words' => $sample->word_count,
            'emoji' => $sample->has_emoji,
            'from' => $sample->import->source_name ?? 'A deleted import',
            'removed' => $sample->excluded_at !== null ? StudioActionPlan::at($sample->excluded_at) : null,
        ];
    }

    /**
     * A sample's labels, axis by axis, in the admin's words; an axis with none left out.
     *
     * @return list<array{axis: string, values: string}>
     */
    private static function labels(StudioSample $sample): array
    {
        $labels = [];

        foreach (StudioSampleLabels::AXES as $axis => $column) {
            $values = StudioSampleLabels::only($axis, $sample->getAttribute($column));

            if ($values !== []) {
                $labels[] = ['axis' => Str::ucfirst($axis), 'values' => implode(' · ', array_map(StudioSampleLabels::label(...), $values))];
            }
        }

        return $labels;
    }

    /**
     * The statistics card: one panel a kind with samples, its figures and the
     * label values its samples carry, the most common first.
     *
     * @param  array<string, array{total: int, median_words: int|null, p90_words: int|null, emoji_share: float, shares: array<string, array<string, float>>}>  $byKind
     * @return list<array<string, mixed>>
     */
    private static function statistics(array $byKind): array
    {
        $panels = [];

        foreach ($byKind as $value => $stats) {
            if ($stats['total'] === 0) {
                continue;
            }

            $axes = [];

            foreach ($stats['shares'] as $axis => $shares) {
                $carried = array_filter($shares, fn (float $share): bool => $share > 0);
                arsort($carried);
                $axes[] = [
                    'axis' => Str::ucfirst($axis),
                    'values' => array_map(
                        fn (string $label, float $share): array => ['label' => StudioSampleLabels::label($label), 'percent' => (int) round($share * 100)],
                        array_keys($carried),
                        $carried,
                    ),
                ];
            }

            $panels[] = [
                'kind' => $value,
                'name' => StudioSampleKind::from($value)->pluralLabel(),
                'total' => number_format($stats['total']),
                'median' => $stats['median_words'],
                'p90' => $stats['p90_words'],
                'emoji' => (int) round($stats['emoji_share'] * 100),
                'axes' => $axes,
            ];
        }

        return $panels;
    }

    /** @return array{label: string, tone: string, dot: bool} */
    private static function state(StudioSampleImportStatus $status): array
    {
        return [
            'label' => $status->label(),
            'tone' => match ($status) {
                StudioSampleImportStatus::Queued => 'neutral',
                StudioSampleImportStatus::Reading => 'info',
                StudioSampleImportStatus::Review => 'warning',
                StudioSampleImportStatus::Saved => 'success',
                StudioSampleImportStatus::Discarded => 'outline',
                StudioSampleImportStatus::Failed => 'danger',
            },
            'dot' => $status === StudioSampleImportStatus::Reading,
        ];
    }

    private static function typeName(string $mime): string
    {
        return match ($mime) {
            'application/json' => 'JSON',
            'text/html' => 'HTML',
            'text/csv' => 'CSV',
            'text/markdown' => 'Markdown',
            'image/jpeg', 'image/png', 'image/webp' => 'Screenshot',
            default => 'Text',
        };
    }

    /** @param  array{kept: int, duplicates: int, unticked: int}  $saved */
    private static function savedMessage(array $saved): string
    {
        $message = number_format($saved['kept']).' '.Str::plural('sample', $saved['kept']).' added to the library';

        return $saved['duplicates'] > 0
            ? $message.' · '.number_format($saved['duplicates']).' already there '.($saved['duplicates'] === 1 ? 'was' : 'were').' left out'
            : $message;
    }

    private static function refusal(CannotManageStudioSamplesException $exception): string
    {
        return match (true) {
            $exception->isNotAllowed() => 'You can’t manage Content Studio any more, so nothing changed.',
            $exception->reason === 'gone' => 'This import no longer exists.',
            $exception->reason === 'sample_gone' => 'This sample is no longer in the library.',
            $exception->status !== null => 'This import is '.Str::lower($exception->status->label()).' now, so nothing changed. The list shows it as it is.',
            default => 'Nothing changed.',
        };
    }

    private function admin(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** Whatever a link or a forged update put here, read as something the page offers. */
    private function normalize(): void
    {
        $this->q = is_string($this->q) ? mb_substr($this->q, 0, 100) : '';
        $this->kind = is_string($this->kind) && StudioSampleKind::tryFrom($this->kind) !== null ? $this->kind : '';
        $this->language = is_string($this->language) && preg_match('/\A[a-z]{2,3}(-[a-z0-9]{2,8})?\z/', $this->language) === 1 ? $this->language : '';
        $this->intent = is_string($this->intent) && in_array($this->intent, StudioSampleLabels::INTENTS, true) ? $this->intent : '';
        $this->show = $this->show === 'removed' ? 'removed' : '';
        $this->pageNumber = ListPageNumber::from($this->pageNumber);
        $this->ticked = array_values(array_filter($this->ticked, fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id))));
    }
}
