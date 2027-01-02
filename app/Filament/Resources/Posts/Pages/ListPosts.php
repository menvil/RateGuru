<?php

namespace App\Filament\Resources\Posts\Pages;

use App\Actions\Moderation\ApprovePostAction;
use App\Actions\Moderation\ErasePostAction;
use App\Actions\Moderation\FinalizePostRemovalAction;
use App\Actions\Moderation\HidePostAction;
use App\Actions\Moderation\MarkUserTrustedAction;
use App\Actions\Moderation\RateMediaContentAction;
use App\Actions\Moderation\RejectPostAction;
use App\Actions\Moderation\RestorePostAction;
use App\Actions\Studio\OpenStudioBoostAction;
use App\Enums\ClassificationMode;
use App\Enums\ClassificationStatus;
use App\Enums\ContentCategory;
use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\PostImageContext;
use App\Enums\PostStatus;
use App\Enums\ReportReason;
use App\Enums\UserRole;
use App\Exceptions\Moderation\CannotEraseException;
use App\Exceptions\Moderation\CannotFinalizeRemovalException;
use App\Exceptions\Moderation\CannotModeratePostException;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotOpenStudioBoostException;
use App\Filament\Resources\Posts\PostResource;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\ListPageNumber;
use App\Filament\Support\ModerationListFormat;
use App\Models\Category;
use App\Models\MediaAsset;
use App\Models\MediaClassification;
use App\Models\Post;
use App\Models\User;
use App\Queries\Games\GamesLosingPostsQuery;
use App\Queries\Posts\ErasurePlanQuery;
use App\Queries\Posts\ModerationPostsQuery;
use App\Support\Games\GameLosingPosts;
use App\Support\Media\PostImagePresenter;
use App\Support\Moderation\ModerationReason;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * Posts in Admin v2: the moderation queue and every other post, a tab at a
 * time, searched and narrowed on the server and read 25 at a time.
 *
 * Pending posts are approved at once or rejected with an optional reason;
 * published ones are hidden with a required reason, hidden ones restored at
 * once — both with Undo. Rows can be selected to approve or hide together.
 * An administrator finalizes the removal of a hidden post, which nothing
 * takes back, or erases a post in any state for good, with its files and
 * every copy of them, once shown all that goes with it. Every change goes through the moderation action that checks
 * the moderator, locks the post and writes the moderation log.
 *
 * An administrator who manages Content Studio's plans may have comments
 * written for a published post — a Studio post or a member's — from its row:
 * Generate comments opens the post's comments plan in the plan's editor
 * (OpenStudioBoostAction).
 */
final class ListPosts extends Page
{
    /** The tabs, in order, and their labels. */
    public const TABS = [
        'all' => 'All',
        'pending' => 'Pending',
        'published' => 'Published',
        'hidden' => 'Hidden',
        'reported' => 'Reported',
        'deleted' => 'Deleted by author',
    ];

    /** The orders a list is read in. Pending waits oldest first; every other tab is newest first. */
    public const SORTS = ['oldest' => 'Oldest first', 'newest' => 'Newest first', 'reports' => 'Most reported'];

    /** How long a moderation reason may be. */
    public const REASON_LIMIT = 500;

    /** A post waiting this many minutes shows its wait in the due colour. */
    private const DUE_AFTER_MINUTES = 120;

    protected static string $resource = PostResource::class;

    protected string $view = 'filament.pages.posts';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    /** The open tab. Typed loosely: whatever a link puts here reads as a tab. */
    #[Url(except: 'pending')]
    public mixed $status = 'pending';

    /** The search over the title, the author and the post's id. */
    #[Url(except: '')]
    public mixed $q = '';

    /** A category's slug, or none for every category. */
    #[Url(except: '')]
    public mixed $category = '';

    /** The order, or none for the tab's own. */
    #[Url(except: '')]
    public mixed $sort = '';

    #[Url(as: 'page', except: 1)]
    public mixed $pageNumber = 1;

    /** @var list<string> the selected posts' ids, as the checkboxes hold them */
    public array $selected = [];

    /**
     * The confirmation on screen: what it confirms and for which posts.
     *
     * @var array{action: 'reject'|'hide'|'finalize'|'erase', ids: list<int>, plan?: string}|null
     */
    #[Locked]
    public ?array $confirming = null;

    public string $reason = '';

    /** The acknowledgement an irreversible confirmation asks for. */
    public bool $acknowledged = false;

    /** The post whose original image is open. */
    #[Locked]
    public ?int $viewing = null;

    /** Whether the viewer may have comments written for a post, asked once a drawing. */
    private ?bool $writesComments = null;

    public function getTitle(): string
    {
        return 'Posts';
    }

    public function mount(): void
    {
        $this->normalize();
    }

    /** A new tab, search, category or order starts again from the first page, with nothing selected. */
    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'q', 'category', 'sort'], true)) {
            $this->pageNumber = 1;
            $this->selected = [];
        }

        $this->normalize();
    }

    public function goToPage(mixed $page): void
    {
        $this->pageNumber = ListPageNumber::from($page);
        $this->selected = [];
    }

    public function clearFilters(): void
    {
        $this->q = '';
        $this->category = '';
        $this->pageNumber = 1;
        $this->selected = [];
    }

    /** Reads the list again, for posts submitted or moderated since it was drawn. Refresh in the top bar calls it. */
    public function refresh(): void
    {
        $this->normalize();
        $this->dispatch('rg-admin-posts-refreshed', at: now()->format('H:i'));
    }

    /** Selects every row on the page, or clears a selection that has any. */
    public function togglePage(): void
    {
        $this->selected = $this->selected !== []
            ? []
            : array_map(strval(...), app(ModerationPostsQuery::class)->pageIds((string) $this->status, (string) $this->q, $this->categoryId(), $this->order(), (int) $this->pageNumber));
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function approve(int $id): void
    {
        $post = $this->find($id);

        if ($post === null || ! $this->attempt(fn () => app(ApprovePostAction::class)->handle($this->moderator(), $post))) {
            return;
        }

        $this->toast('“'.self::shortTitle($post).'” approved and published');
    }

    public function approveSelected(): void
    {
        $posts = app(ModerationPostsQuery::class)->among($this->selectedIds())->where('posts.status', PostStatus::Pending)->get();
        $approved = 0;

        foreach ($posts as $post) {
            $approved += $this->attempt(fn () => app(ApprovePostAction::class)->handle($this->moderator(), $post), quietly: true) ? 1 : 0;
        }

        $this->selected = [];
        $this->toast($approved.' '.Str::plural('post', $approved).' approved and published'.self::skipped($posts->count() - $approved));
    }

    public function askToReject(int $id): void
    {
        $this->ask('reject', [$id]);
    }

    public function askToHide(int $id): void
    {
        $this->ask('hide', [$id]);
    }

    public function askToHideSelected(): void
    {
        $ids = array_values(app(ModerationPostsQuery::class)->among($this->selectedIds())->where('posts.status', PostStatus::Published)->pluck('posts.id')->map(fn (mixed $id): int => (int) $id)->all());

        if ($ids !== []) {
            $this->ask('hide', $ids);
        }
    }

    public function askToFinalize(int $id): void
    {
        $post = $this->find($id);

        if ($post !== null && $this->moderator()->can('finalizeRemoval', $post)) {
            $this->ask('finalize', [$id]);
        }
    }

    public function askToErase(int $id): void
    {
        $post = $this->find($id);

        if ($post !== null && $this->moderator()->can('erase', $post)) {
            try {
                // What is confirmed is what is on screen: something that joins it meanwhile is shown first.
                $plan = app(ErasePostAction::class)->plan($post)->signature();
            } catch (CannotEraseException $exception) {
                $this->toast($exception->getMessage(), tone: 'error');

                return;
            }

            $this->ask('erase', [$id]);
            $this->confirming['plan'] = $plan;
        }
    }

    public function closeConfirmation(): void
    {
        $this->confirming = null;
        $this->reason = '';
        $this->acknowledged = false;
        $this->resetErrorBag();
    }

    /** Does what the confirmation on screen confirms, with its reason. */
    public function confirm(): void
    {
        if ($this->confirming === null) {
            return;
        }

        ['action' => $action, 'ids' => $ids] = $this->confirming;

        // Held to its limits as it is stored: without the spaces at its ends.
        // As it is stored (ModerationReason): what renders as nothing at either end, not only ASCII blanks.
        $this->reason = ModerationReason::normalize($this->reason);

        $irreversible = in_array($action, ['finalize', 'erase'], true);

        $this->validate(
            [
                'reason' => [$action === 'reject' ? 'nullable' : 'required', 'string', 'min:3', 'max:'.self::REASON_LIMIT],
                'acknowledged' => $irreversible ? ['accepted'] : [],
            ],
            [
                'reason.required' => $irreversible ? 'Give the internal reason.' : 'Give the reason, or choose one above.',
                'reason.min' => 'Say a little more: at least 3 characters.',
                'reason.max' => 'Keep it to '.number_format(self::REASON_LIMIT).' characters or fewer.',
                'acknowledged.accepted' => 'Tick the box to confirm this can’t be undone.',
            ],
        );

        $reason = $this->reason !== '' ? $this->reason : null;

        if ($action === 'erase') {
            $this->erase($ids[0], (string) $reason, (string) ($this->confirming['plan'] ?? ''));

            return;
        }

        $posts = app(ModerationPostsQuery::class)->among($ids)->get();
        $done = [];

        foreach ($posts as $post) {
            $succeeded = $this->attempt(fn () => match ($action) {
                'reject' => app(RejectPostAction::class)->handle($this->moderator(), $post, $reason),
                'hide' => app(HidePostAction::class)->handle($this->moderator(), $post, $reason),
                'finalize' => app(FinalizePostRemovalAction::class)->handle($this->moderator(), $post, (string) $reason),
            }, quietly: count($ids) > 1);

            if ($succeeded) {
                $done[] = $post;
            }
        }

        $this->closeConfirmation();
        $this->selected = [];

        if ($done === []) {
            // A single post that failed has said so already; several that all
            // failed, or posts no longer there at all, have not.
            if (count($ids) > 1 || $posts->isEmpty()) {
                $this->nothingDone(count($ids));
            }

            return;
        }

        $one = count($ids) === 1;
        $doneIds = array_map(fn (Post $post): int => (int) $post->id, $done);

        match ($action) {
            'reject' => $this->toast('“'.self::shortTitle($done[0]).'” rejected'),
            'finalize' => $this->toast('Removal of #'.$done[0]->id.' finalized'),
            'hide' => $this->toast(
                ($one ? '“'.self::shortTitle($done[0]).'” hidden' : count($done).' posts hidden').self::skipped(count($ids) - count($done)),
                ['label' => 'Undo', 'event' => 'restore-posts', 'params' => ['ids' => $doneIds]],
            ),
        };
    }

    private function erase(int $id, string $reason, string $plan): void
    {
        try {
            $finished = app(ErasePostAction::class)->handle($this->moderator(), $id, $reason, $plan);
        } catch (CannotEraseException $exception) {
            $this->toast($exception->getMessage(), tone: 'error');
            // Shown again as it is now, the reason kept: what changed may be exactly what stops them.
            $this->acknowledged = false;
            $post = $this->find($id);

            try {
                $post === null ? $this->closeConfirmation() : $this->confirming = ['action' => 'erase', 'ids' => [$id], 'plan' => app(ErasePostAction::class)->plan($post)->signature()];
            } catch (CannotEraseException) {
                // Its files are being moved right now, as the toast says: asked for again once they are at rest.
                $this->closeConfirmation();
            }

            return;
        }

        $this->closeConfirmation();
        $this->selected = [];
        $this->toast('#'.$id.' is erased'.($finished ? '' : '. Some of its files are still being deleted: they are tried again every hour'));
    }

    public function restore(int $id): void
    {
        $post = $this->find($id);

        if ($post === null || ! $this->attempt(fn () => app(RestorePostAction::class)->handle($this->moderator(), $post))) {
            return;
        }

        $this->toast(
            '“'.self::shortTitle($post).'” restored and visible again',
            ['label' => 'Undo', 'event' => 'hide-posts-again', 'params' => ['ids' => [$id]]],
        );
    }

    /**
     * Undo after hiding: the posts are published again.
     *
     * @param  list<int|string>  $ids
     */
    #[On('restore-posts')]
    public function restorePosts(array $ids): void
    {
        $ids = self::ids($ids);
        $posts = app(ModerationPostsQuery::class)->among($ids)->get();
        $restored = $posts->filter(fn (Post $post): bool => $this->attempt(fn () => app(RestorePostAction::class)->handle($this->moderator(), $post), quietly: true))->values();

        match ($restored->count()) {
            0 => $this->nothingUndone($ids, $posts->count()),
            1 => $this->toast('“'.self::shortTitle($restored->first()).'” is visible again'),
            default => $this->toast($restored->count().' posts are visible again'),
        };
    }

    /**
     * Undo after restoring: the posts are hidden again.
     *
     * @param  list<int|string>  $ids
     */
    #[On('hide-posts-again')]
    public function hidePostsAgain(array $ids): void
    {
        $ids = self::ids($ids);
        $posts = app(ModerationPostsQuery::class)->among($ids)->get();
        $hidden = $posts->filter(fn (Post $post): bool => $this->attempt(fn () => app(HidePostAction::class)->handle($this->moderator(), $post), quietly: true))->values();

        match ($hidden->count()) {
            0 => $this->nothingUndone($ids, $posts->count()),
            1 => $this->toast('“'.self::shortTitle($hidden->first()).'” is hidden again'),
            default => $this->toast($hidden->count().' posts are hidden again'),
        };
    }

    public function view(int $id): void
    {
        if ($this->find($id)?->imageAsset !== null) {
            $this->viewing = $id;
        }
    }

    public function closeViewer(): void
    {
        $this->viewing = null;
    }

    /**
     * Generate comments: the post's comments plan — the Draft it has, or a
     * new one — opened in the plan's editor, on its Discussion step.
     */
    public function generateComments(int $id): void
    {
        try {
            $plan = app(OpenStudioBoostAction::class)->handle($this->moderator(), $id);
        } catch (CannotManageStudioPlanException) {
            $this->toast('You can’t manage Content Studio plans, so no comments were prepared.', tone: 'error');

            return;
        } catch (CannotOpenStudioBoostException) {
            $this->toast('This post is no longer published, so no comments can be written for it.', tone: 'error');

            return;
        }

        $this->redirect(EditStudioPlan::getUrl(['record' => $plan->id]));
    }

    /**
     * A moderator's word on whether the post's picture is SFW or NSFW: set on
     * its media and every post showing it, and never changed by the
     * classifiers after.
     */
    public function setContentRating(mixed $id, mixed $rating): void
    {
        $post = is_int($id) || (is_string($id) && ctype_digit($id)) ? $this->find((int) $id) : null;
        $rating = is_string($rating) ? ContentRating::tryFrom($rating) : null;

        if ($post?->imageAsset === null || ! in_array($rating, ContentRating::moderatorChoices(), true)) {
            return;
        }

        if (! $this->moderator()->can('rateContent', $post)) {
            $this->toast('You may not rate this post\'s picture.', tone: 'error');

            return;
        }

        try {
            app(RateMediaContentAction::class)->handle($this->moderator(), $post->imageAsset, $rating);
        } catch (CannotModeratePostException) {
            $this->toast('You may not rate this post\'s picture.', tone: 'error');

            return;
        }

        $this->toast('“'.self::shortTitle($post).'” marked '.$rating->label());
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $query = app(ModerationPostsQuery::class);
        $counts = $query->counts();
        $categories = Category::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'slug']);
        $paginator = $query->paginate((string) $this->status, (string) $this->q, $this->categoryId(), $this->order(), (int) $this->pageNumber);

        // The last page emptied — its posts approved or rejected — while
        // earlier ones still have some: show the last one there is, not an
        // empty queue, and say so in the address.
        if ($paginator->total() > 0 && $paginator->currentPage() > $paginator->lastPage()) {
            $this->pageNumber = $paginator->lastPage();
            $paginator = $query->paginate((string) $this->status, (string) $this->q, $this->categoryId(), $this->order(), $this->pageNumber);
        }

        $oldest = $query->oldestPendingAt();

        return [
            'tabs' => collect(self::TABS)->map(fn (string $label, string $id): array => [
                'id' => $id,
                'label' => $label,
                'count' => number_format($counts[$id]),
                'href' => PostResource::getUrl('index', $id === 'pending' ? [] : ['status' => $id]),
                'attributes' => ['wire:click.prevent' => "\$set('status', '{$id}')"],
            ])->values()->all(),
            'stats' => [
                'waiting' => number_format($counts['pending']),
                'oldest' => $oldest !== null ? ModerationListFormat::age($oldest) : '—',
                'reported' => number_format($counts['reported']),
            ],
            'categories' => $categories->map(fn (Category $category): array => ['value' => $category->slug, 'label' => $category->name])->all(),
            'categoryName' => $categories->firstWhere('slug', $this->category)?->name,
            'order' => $this->order(),
            'paginator' => $paginator,
            'rows' => array_map(fn (Post $post): array => $this->row($post), $paginator->items()),
            'filtered' => trim((string) $this->q) !== '' || $this->category !== '',
            'selection' => $this->selection(),
            'confirmation' => $this->confirmation(),
            'reasons' => array_map(
                fn (ReportReason $reason): string => Str::ucfirst(str_replace('_', ' ', $reason->value)),
                array_filter(ReportReason::cases(), fn (ReportReason $reason): bool => $reason !== ReportReason::Other),
            ),
            'viewer' => $this->viewer(),
        ];
    }

    /**
     * One post as its row shows it.
     *
     * @return array<string, mixed>
     */
    private function row(Post $post): array
    {
        $author = $post->user;
        $pending = $post->status === PostStatus::Pending;
        $waited = $post->created_at !== null ? (int) $post->created_at->diffInMinutes(now(), true) : 0;
        $finalized = $post->isModerationRemovalFinalized();
        $canFinalize = $this->moderator()->can('finalizeRemoval', $post);
        $url = $post->status === PostStatus::Published && ! $post->trashed() ? route('posts.show', $post) : null;
        $authorUrl = $author !== null && UserResource::canEdit($author) ? UserResource::getUrl('edit', ['record' => $author]) : null;
        // Finalizing is an administrator's, and only a hidden post's.
        $finalize = match (true) {
            ! $canFinalize || $finalized || $post->trashed() => null,
            $post->status === PostStatus::Hidden => 'available',
            $post->status === PostStatus::Published => 'hide first',
            default => null,
        };

        return [
            'id' => (int) $post->id,
            'title' => $post->title,
            // The language the post was read as, and how surely — or none yet (docs/architecture/language-ranking.md).
            'meta' => '#'.$post->id.($post->category !== null ? ' · '.$post->category->name : '')
                .' · '.($post->language !== null ? $post->language.' '.round(100 * (float) $post->language_share).'%' : 'no language'),
            'thumbnail' => app(PostImagePresenter::class)->forModeration()->thumbnailUrl($post),
            'hasImage' => $post->imageAsset !== null,
            // A video or animation: its thumbnail is its poster.
            'isVideo' => $post->imageAsset !== null && $post->imageAsset->media_type !== MediaType::Image,
            'url' => $url,
            'muted' => $post->trashed() || $finalized,
            'author' => $author === null ? null : [
                'name' => (string) ($author->username ?? $author->name),
                'initials' => ModerationListFormat::initials((string) ($author->username ?? $author->name)),
                'meta' => self::trust($author).' · '.number_format((int) $author->posts_count).' '.Str::plural('post', (int) $author->posts_count),
                'url' => $authorUrl,
            ],
            'status' => self::status($post),
            'reports' => (int) $post->reports_count,
            'created' => $post->created_at !== null ? ModerationListFormat::when($post->created_at) : '—',
            'waiting' => $pending ? 'Waiting '.ModerationListFormat::age($post->created_at ?? now()) : null,
            'due' => $pending && $waited >= self::DUE_AFTER_MINUTES,
            'approve' => $pending,
            'reject' => $pending,
            'hide' => $post->status === PostStatus::Published && ! $post->trashed(),
            'restore' => $post->status === PostStatus::Hidden && ! $finalized && ! $post->trashed() && $this->moderator()->can('restore', $post),
            'final' => $finalized,
            'finalize' => $finalize,
            // Comments written for it by Personas, Content Studio's: a published post only.
            'comments' => $url !== null && $this->writesComments(),
            'erase' => $this->moderator()->can('erase', $post),
            'menu' => $url !== null || $post->imageAsset !== null || $authorUrl !== null || $finalize !== null || $this->moderator()->can('erase', $post),
            'selected' => in_array((int) $post->id, $this->selectedIds(), true),
        ];
    }

    /**
     * What the selected posts can have done to them: approving the pending
     * ones, hiding the published ones, and how many are neither.
     *
     * @return array{count: int, pending: int, published: int, skipped: int}|null
     */
    private function selection(): ?array
    {
        $ids = $this->selectedIds();

        if ($ids === []) {
            return null;
        }

        $statuses = app(ModerationPostsQuery::class)->among($ids)->get(['posts.id', 'posts.status', 'posts.deleted_at'])
            ->map(fn (Post $post): ?PostStatus => $post->trashed() ? null : $post->status);
        $pending = $statuses->filter(fn (?PostStatus $status): bool => $status === PostStatus::Pending)->count();
        $published = $statuses->filter(fn (?PostStatus $status): bool => $status === PostStatus::Published)->count();

        return [
            'count' => count($ids),
            'pending' => $pending,
            'published' => $published,
            'skipped' => count($ids) - $pending - $published,
        ];
    }

    /**
     * The confirmation on screen, with the posts it is about as they are now.
     *
     * @return array{action: string, games: list<GameLosingPosts>, erases: array{files: int, posts: list<string>, avatars: list<string>, games: list<GameLosingPosts>, uses: list<string>, unknown: int}|null, posts: list<array{id: int, title: string, meta: string}>}|null
     */
    private function confirmation(): ?array
    {
        if ($this->confirming === null) {
            return null;
        }

        $posts = app(ModerationPostsQuery::class)->among($this->confirming['ids'])->with('user')->orderBy('posts.id')->get();

        if ($posts->isEmpty()) {
            return null;
        }

        return [
            'action' => $this->confirming['action'],
            // Hiding takes a post from the live games that show it; the others are out of view already.
            'games' => $this->confirming['action'] === 'hide' ? app(GamesLosingPostsQuery::class)->ifTheyLeft(array_values(array_map(intval(...), $posts->modelKeys()))) : [],
            'erases' => $this->confirming['action'] === 'erase' ? $this->whatErasingTakes($posts->firstOrFail()) : null,
            'posts' => array_values($posts->map(fn (Post $post): array => [
                'id' => (int) $post->id,
                'title' => $post->title,
                'meta' => implode(' · ', array_filter([
                    '#'.$post->id,
                    $post->user?->username,
                    $this->confirming['action'] === 'hide'
                        ? number_format((int) $post->reports_count).' '.Str::plural('report', (int) $post->reports_count)
                        : ($this->confirming['action'] === 'finalize' ? self::status($post)['label'] : ($post->created_at !== null ? ModerationListFormat::when($post->created_at) : null)),
                ])),
            ])->all()),
        ];
    }

    /**
     * All that goes with a post erased for good, for the confirmation: the
     * other posts with the same picture, whose avatar it is, the games those
     * posts stop, what else shows it, and how many files have no fingerprint
     * to be found by yet.
     *
     * @return array{files: int, posts: list<string>, avatars: list<string>, games: list<GameLosingPosts>, uses: list<string>, unknown: int}
     */
    private function whatErasingTakes(Post $post): array
    {
        $plan = app(ErasurePlanQuery::class)->forPost($post);
        $others = array_values(array_diff($plan->postIds, [(int) $post->id]));

        return [
            'files' => count($plan->assetIds),
            'posts' => array_values(Post::withTrashed()->whereKey($others)->orderBy('id')->get(['id', 'title'])->map(fn (Post $other): string => '#'.$other->id.' '.$other->title)->all()),
            'avatars' => array_values(User::query()->whereKey($plan->avatarUserIds)->orderBy('id')->get(['id', 'username', 'name'])->map(fn (User $user): string => (string) ($user->username ?? $user->name))->all()),
            'games' => app(GamesLosingPostsQuery::class)->ifTheyLeft($plan->postIds),
            'uses' => $plan->otherUses,
            'unknown' => $plan->assetIds === [] ? 0 : MediaAsset::withTrashed()->where('status', MediaStatus::Ready)->whereNull('checksum_sha256')->whereNull('metadata->files_removed_at')->count(),
        ];
    }

    /**
     * The original image of the post being viewed, what it is, its content
     * rating, and what each classifier last said about it.
     *
     * @return array{id: int, title: string, url: string, poster: ?string, video: bool, meta: string, rating: array{label: string, tone: string, value: string, byModerator: bool}, canRate: bool, classifiers: list<string>}|null
     */
    private function viewer(): ?array
    {
        // Its variants too: a video's picture is its poster, a variant.
        $post = $this->viewing !== null ? $this->find($this->viewing)?->loadMissing('imageAsset.variants') : null;
        $asset = $post?->imageAsset;
        $presenter = app(PostImagePresenter::class)->forModeration();
        $url = $post !== null ? $presenter->url($post) : null;
        // A video plays its master here, its poster shown until it starts —
        // also when the poster's file is missing: the video still opens.
        $video = $post !== null ? $presenter->video($post, PostImageContext::Fullscreen) : null;

        if ($post === null || $asset === null || ($url === null && $video === null)) {
            return null;
        }

        return [
            'id' => $post->id,
            'title' => $post->title,
            'url' => $video->src ?? $url,
            'poster' => $url,
            'video' => $video !== null,
            'meta' => implode(' · ', array_filter([
                '#'.$post->id,
                $asset->width !== null && $asset->height !== null ? $asset->width.' × '.$asset->height : null,
                $asset->duration_ms !== null ? round($asset->duration_ms / 1000, 1).' s' : null,
                Str::upper(Str::after((string) $asset->mime_type, '/')),
                Number::fileSize((int) $asset->byte_size, precision: 1),
                $asset->disk,
            ])),
            'rating' => self::contentRating($asset),
            'canRate' => $this->moderator()->can('rateContent', $post),
            'classifiers' => self::classifiers($asset),
            // Where it came from, for the moderator to open the original:
            // the link it was taken from, or none for a file uploaded; and
            // the source the author named, when it says something else.
            'takenFrom' => self::link($asset->takenFrom()),
            'source' => $post->source_url !== null && $post->source_url !== $asset->takenFrom() ? self::link($post->source_url) : null,
        ];
    }

    /**
     * A link a moderator may open: an http(s) address only, with its host to
     * name it by.
     *
     * @return array{url: string, host: string}|null
     */
    private static function link(?string $url): ?array
    {
        $scheme = strtolower((string) parse_url((string) $url, PHP_URL_SCHEME));
        $host = (string) parse_url((string) $url, PHP_URL_HOST);

        return $url !== null && in_array($scheme, ['http', 'https'], true) && $host !== ''
            ? ['url' => $url, 'host' => preg_replace('/^www\./', '', strtolower($host))]
            : null;
    }

    /** @return array{label: string, tone: string, value: string, byModerator: bool} */
    private static function contentRating(MediaAsset $asset): array
    {
        $byModerator = $asset->content_rating_source === ContentRatingSource::Moderator;
        $by = $byModerator ? ' · by a moderator' : '';

        return [
            'value' => $asset->content_rating->value,
            'byModerator' => $byModerator,
            'label' => $asset->content_rating->label().($asset->content_rating === ContentRating::Unknown ? '' : $by),
            'tone' => match ($asset->content_rating) {
                ContentRating::Sfw => 'success',
                ContentRating::Nsfw => 'danger',
                ContentRating::Unknown => 'outline',
            },
        ];
    }

    /**
     * Each classifier's latest answer, one line apiece: its name and mode,
     * then its three strongest categories — or that it failed.
     *
     * @return list<string>
     */
    private static function classifiers(MediaAsset $asset): array
    {
        // Each classifier's latest row, chosen by the database, before the
        // limit: one answering often never pushes another's out.
        return array_values($asset->classifications()
            ->select(['id', 'classifier', 'mode', 'status', 'scores'])
            ->whereNotExists(MediaClassification::query()
                ->from('media_classifications as newer')
                ->whereColumn('newer.media_asset_id', 'media_classifications.media_asset_id')
                ->whereColumn('newer.classifier', 'media_classifications.classifier')
                ->whereColumn('newer.id', '>', 'media_classifications.id'))
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(function (MediaClassification $classification): string {
                $name = $classification->classifier.($classification->mode === ClassificationMode::Shadow ? ' (shadow)' : '');

                if ($classification->status === ClassificationStatus::Failed) {
                    return $name.': failed';
                }

                $scores = collect($classification->scores ?? [])
                    ->map(fn (mixed $score): float => (float) $score)
                    ->filter(fn (float $score): bool => $score >= 0.05)
                    ->sortDesc()
                    ->take(3)
                    ->map(fn (float $score, string $category): string => (ContentCategory::tryFrom($category)?->label() ?? $category).' '.number_format($score, 2))
                    ->implode(' · ');

                return $name.': '.($scores !== '' ? $scores : 'nothing found');
            })
            ->all());
    }

    /**
     * The badge a post's status shows, and the note under it.
     *
     * @return array{label: string, tone: string, dot: bool, note: ?string}
     */
    private static function status(Post $post): array
    {
        return match (true) {
            $post->isAuthorDeleted() => ['label' => 'Deleted by author', 'tone' => 'outline', 'dot' => false, 'note' => 'Retained for audit'],
            $post->isModerationRemovalFinalized() => ['label' => 'Removal finalized', 'tone' => 'neutral', 'dot' => false, 'note' => 'Retained internally'],
            $post->status === PostStatus::Pending => ['label' => 'Pending', 'tone' => 'warning', 'dot' => false, 'note' => null],
            $post->status === PostStatus::Published => ['label' => 'Published', 'tone' => 'success', 'dot' => true, 'note' => null],
            $post->status === PostStatus::Hidden => ['label' => 'Hidden', 'tone' => 'neutral', 'dot' => false, 'note' => 'Restorable'],
            $post->status === PostStatus::Rejected => ['label' => 'Rejected', 'tone' => 'danger', 'dot' => false, 'note' => $post->getAttribute('rejection_reason')],
            default => ['label' => Str::ucfirst($post->status->value), 'tone' => 'outline', 'dot' => false, 'note' => null],
        };
    }

    /**
     * Whether an author publishes at once: trusted, and — unless staff — with a
     * confirmed email address. The same rule as CreatePostAction: a Persona's
     * posts always wait, and a Persona is not staff.
     */
    private static function trust(User $author): string
    {
        return match (true) {
            $author->role === UserRole::Persona => 'Always reviewed',
            (int) $author->trust_level < MarkUserTrustedAction::TRUSTED_LEVEL => 'Not trusted',
            ! ($author->role?->isStaff() ?? false) && ! $author->hasVerifiedEmail() => 'Email not confirmed',
            default => 'Trusted',
        };
    }

    private static function shortTitle(?Post $post): string
    {
        return Str::limit((string) $post?->title, 38, '…');
    }

    private static function skipped(int $skipped): string
    {
        return $skipped > 0 ? ' · '.$skipped.' skipped: '.($skipped === 1 ? 'it' : 'they').' changed meanwhile' : '';
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_map(intval(...), array_filter($ids, fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id))))));
    }

    /** @return list<int> */
    private function selectedIds(): array
    {
        return self::ids($this->selected);
    }

    /**
     * @param  'reject'|'hide'|'finalize'|'erase'  $action
     * @param  list<int>  $ids
     */
    private function ask(string $action, array $ids): void
    {
        $this->confirming = ['action' => $action, 'ids' => $ids];
        $this->reason = '';
        $this->acknowledged = false;
        $this->resetErrorBag();
    }

    private function find(int $id): ?Post
    {
        return app(ModerationPostsQuery::class)->among([$id])->with(['user', 'imageAsset'])->first();
    }

    /**
     * Runs one moderation action, and says in a toast why it did not happen:
     * someone else moderated the post meanwhile, or this moderator may not.
     */
    private function attempt(callable $action, bool $quietly = false): bool
    {
        try {
            $action();

            return true;
        } catch (CannotModeratePostException|CannotFinalizeRemovalException $exception) {
            if (! $quietly) {
                $this->toast('This post changed meanwhile, so nothing was done. The list now shows it as it is.', tone: 'error');
            }

            return false;
        }
    }

    /**
     * An Undo that changed nothing, said by what its ids found, each counted
     * once: posts there but no longer as left changed meanwhile; none there
     * at all are gone since the toast went up; no id a post can have is
     * nothing to say.
     *
     * @param  list<int>  $ids
     */
    private function nothingUndone(array $ids, int $found): void
    {
        if ($found > 0) {
            $this->nothingDone($found);

            return;
        }

        if ($ids !== []) {
            $this->toast((count($ids) === 1 ? 'This post no longer exists' : 'These posts no longer exist').', so nothing was done.', tone: 'error');
        }
    }

    private function nothingDone(int $asked): void
    {
        $this->toast(($asked === 1 ? 'This post' : 'These posts').' changed meanwhile, so nothing was done. The list now shows '.($asked === 1 ? 'it' : 'them').' as '.($asked === 1 ? 'it is' : 'they are').'.', tone: 'error');
    }

    /** @param array{label: string, event: string, params: array<string, mixed>}|null $action */
    private function toast(string $message, ?array $action = null, string $tone = 'success'): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: $tone, action: $action);
    }

    private function writesComments(): bool
    {
        return $this->writesComments ??= Gate::allows('manage-studio-plans');
    }

    private function moderator(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function order(): string
    {
        return is_string($this->sort) && array_key_exists($this->sort, self::SORTS) ? $this->sort : ($this->status === 'pending' ? 'oldest' : 'newest');
    }

    private function categoryId(): ?int
    {
        if ($this->category === '') {
            return null;
        }

        $id = Category::query()->where('slug', $this->category)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /** Whatever a link or a forged update put here, read as something the page offers. */
    private function normalize(): void
    {
        // A string the page offers, never cast: an array from the address
        // would only break the page.
        $this->status = is_string($this->status) && array_key_exists($this->status, self::TABS) ? $this->status : 'pending';
        $this->q = is_string($this->q) ? mb_substr($this->q, 0, 100) : '';
        $this->category = is_string($this->category) && Category::query()->where('slug', $this->category)->exists() ? $this->category : '';
        $this->sort = is_string($this->sort) && array_key_exists($this->sort, self::SORTS) ? $this->sort : '';
        $this->pageNumber = ListPageNumber::from($this->pageNumber);
        $this->selected = array_map(strval(...), $this->selectedIds());
    }
}
