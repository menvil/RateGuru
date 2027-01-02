<?php

namespace App\Filament\Resources\StudioPlans\Concerns;

use App\Actions\Import\ResolvedMediaLink;
use App\Actions\Import\ResolveMediaLinkAction;
use App\Actions\Import\StoreImportedImageAction;
use App\Actions\Moderation\RateMediaContentAction;
use App\Actions\Studio\EndOutdatedStudioThreadsAction;
use App\Actions\Studio\RemoveStudioPlanImageAction;
use App\Actions\Studio\RequestStudioImageAnalysisAction;
use App\Actions\Studio\SetStudioPlanImageAction;
use App\Actions\Studio\SetStudioPlanLanguageAction;
use App\Actions\Studio\SetStudioPlanVideoAction;
use App\Actions\Studio\UpdateStudioPlanAction;
use App\Data\Studio\StudioPlanData;
use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Enums\ImageInputSource;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\PostImageContext;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanApprovalProblem;
use App\Enums\StudioPlanApprovalWarning;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioPlanStatus;
use App\Enums\StudioPostTextGenerationStatus;
use App\Exceptions\Abuse\RateLimitExceededException;
use App\Exceptions\Import\ImportDomainBlockedException;
use App\Exceptions\Import\MediaLinkRefusedException;
use App\Exceptions\Import\UnsafeImportUrlException;
use App\Exceptions\Import\UrlImportDisabledException;
use App\Exceptions\Moderation\CannotModeratePostException;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotRequestStudioImageAnalysisException;
use App\Filament\Resources\StudioPlans\StudioActionPlan;
use App\Filament\Resources\StudioPlans\StudioPlanFormat;
use App\Filament\Resources\StudioPlans\StudioPlanResource;
use App\Filament\Support\AdminTimeZone;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Livewire\Admin\StudioPlanDiscussionVotesEditor;
use App\Livewire\Admin\StudioPlanPostVotesEditor;
use App\Livewire\Admin\StudioPlanTextSuggestionsCard;
use App\Models\Category;
use App\Models\MediaAsset;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\StudioPlanVote;
use App\Models\Tag;
use App\Models\User;
use App\Queries\Categories\ActiveCategoriesQuery;
use App\Queries\Personas\PersonasQuery;
use App\Queries\Studio\StudioPlanThreadQuery;
use App\Services\Media\Exceptions\ImageIngestException;
use App\Services\Media\Exceptions\VideoIngestException;
use App\Services\Media\Exceptions\VideoTooLargeException;
use App\Services\Media\Exceptions\VideoTooLongException;
use App\Support\Import\ImportProviderDetector;
use App\Support\Locale\LocaleManager;
use App\Support\Media\PostImagePresenter;
use App\Support\Posts\PostContentRules;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Studio\StudioAuthorForLanguage;
use App\Support\Studio\StudioDiscussionValidationRules;
use App\Support\Studio\StudioExecutionSwitch;
use App\Support\Studio\StudioPlanApprovalPreflight;
use App\Support\Studio\StudioPlanValidationRules;
use App\Support\Studio\StudioVoteValidationRules;
use App\Support\StudioAi\StudioLanguage;
use App\Support\StudioAi\StudioPostTextContext;
use App\Support\StudioAi\StudioPostWriter;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * A publication plan as its editor holds it (CreateStudioPlan,
 * EditStudioPlan), in three steps — Post, Discussion and Publication — that
 * only change what is on screen: moving between them saves nothing and loses
 * nothing. The Post step has two tabs, its media and texts and its votes
 * (StudioPlanPostVotesEditor), which Continue and Back go through in turn, as
 * the prototype does. Its media and texts are one page: the photo or video,
 * its analysis, Generate post — the post written from its media, then its
 * thread (StudioPlanTextSuggestionsCard) — the title and description
 * options, and the post's language, texts, author, category, tags and
 * answers.
 *
 * What is typed or chosen is a draft until Save in the top bar (NAV-02): the
 * browser compares it to `saved` to count what is unsaved, and Discard puts
 * the saved values back. The draft is checked with the rules the Content
 * Studio actions check it with again (StudioPlanValidationRules), and nothing
 * in it can carry a status, a creator or a version.
 *
 * The photo is no part of the draft. One chosen from the computer — picked or
 * dropped — or imported from a link or a social post is stored on the plan
 * the moment it arrives, through SetStudioPlanImageAction against the
 * version the editor last read or wrote (a new publication's first photo
 * makes its Draft first), and its analysis is asked for at once. Only the
 * photo and the version change: the texts on screen stay as typed, and as
 * unsaved as they were, so the next Save is no conflict with the photo.
 *
 * The post's language is no part of the draft either, for a publication: one
 * chosen is saved on the plan at once, alone, through
 * SetStudioPlanLanguageAction against the version the editor holds — the
 * rest staying as typed and unsaved — and the post's card writes the post
 * again in it once it has settled (StudioPlanTextSuggestionsCard). A final
 * title or description the administrator gave before is kept, and said to be
 * in the language it was given in (`ownTexts`).
 *
 * Once the post's request for media just kept here — or Generate post's, or
 * the post written again in a language just chosen — has written the title
 * options, the thread is asked for (postWritten()): written for the title
 * typed or chosen, or else for the first option, put in the draft as
 * choosing it would; the draft saved first when it has changes, as Generate
 * tree saves it. A title changed afterwards offers Write the thread again,
 * never writing it by itself.
 *
 * Comments for a published post (a boost) have no post of their own to
 * write: their Post step shows the post they comment on as it is now, on its
 * Post tab, read only, and the post votes editor on that post on its Votes
 * tab — the same two tabs, Back and Continue as a publication's Post step —
 * then Discussion and Publication, that post's card over every step, and
 * their date as the start.
 *
 * Dates are shown and typed in the administrator's time zone
 * (AdminTimeZone) — the browser says it once the page is drawn — and stored
 * in UTC.
 */
trait EditsStudioPlan
{
    /** The editor's steps, in order: key => [label, what it holds]. */
    public const STEPS = [
        'post' => ['Post', 'Media, texts, author & votes'],
        'discussion' => ['Discussion', 'Comments & their votes'],
        'publication' => ['Publication', 'Plan & timeline'],
    ];

    /**
     * A boost's steps, in order: it has no post of its own to write, so its
     * Post step holds the post it targets, as it is now, and the votes and
     * answers it prepares there, before its comments.
     */
    public const BOOST_STEPS = [
        'post' => ['Post', 'The post as it is & its votes'],
        'discussion' => ['Discussion', 'Comments & their votes'],
        'publication' => ['Publication', 'Start & timeline'],
    ];

    /**
     * Where the page keeps, by plan, the title Generate post put in the
     * draft, so a later Generate post replaces that one — and never a title
     * typed or chosen.
     */
    public const FILLED_TITLE_SESSION = 'rg-admin-studio-filled-title';

    /** The most Personas, and tags, offered at once to choose from. */
    private const CHOICES = 8;

    /**
     * Where each page's language saves are kept, by plan and page: the
     * version each was made from, and the one it left.
     */
    private const LANGUAGE_SAVES_CACHE = 'rg-admin-studio-language-saves';

    /** How long a page's language saves are kept: far longer than any request on its way. */
    private const LANGUAGE_SAVES_SECONDS = 3600;

    /** The other editors on the page whose writes and Reloads this one follows: the discussion's, the post votes' and the comment votes'. */
    private const OTHER_EDITORS = ['discussion', StudioPlanPostVotesEditor::SOURCE, StudioPlanDiscussionVotesEditor::SOURCE];

    /**
     * The sites a pasted link is named as a post of ("Detected: Instagram
     * post."), each with the hosts that mark a link as its. Any other public
     * page works too; it is only not named.
     */
    private const PLATFORMS = [
        'Instagram' => ['instagram.com'],
        'X' => ['x.com', 'twitter.com'],
        'YouTube' => ['youtube.com', 'youtu.be'],
        'RedGifs' => ['redgifs.com'],
        'Facebook' => ['facebook.com', 'fb.com', 'fb.watch'],
        'Pinterest' => ['pinterest.com', 'pin.it'],
    ];

    /** What a link to a site blocked in Project settings says (BlockedImportDomains). */
    private const BLOCKED_SITE = 'Links from this site are blocked in Project settings. Download the image and upload it instead.';

    /**
     * The step on screen. Not part of the draft, and changed only through
     * goToStep() and the save that shows a step with something to fix, never
     * set from the browser.
     */
    #[Locked]
    public string $step = 'post';

    /**
     * The Post step's tab on screen: its media and texts — a boost's post as
     * it is now — or its votes (StudioPlanPostVotesEditor). Changed only
     * through showPostTab() and the steps' Back and Continue, never set from
     * the browser.
     */
    #[Locked]
    public string $postTab = 'texts';

    /** The post's title. Not `$title`, which is the page's own. */
    public string $postTitle = '';

    public string $postDescription = '';

    /** The language the post is written in: a site locale code, the project's default until another is chosen. */
    public string $postLanguage = '';

    public string $sourceUrl = '';

    /** The chosen Persona's id, or '' for none. */
    public string $authorUserId = '';

    /**
     * Whether the administrator chose the author by hand on this page
     * (chooseAuthor()): one so chosen stays the author when the post is
     * given a language it writes besides its own (updatedPostLanguage()).
     * Not for the author as saved, nor one drawn at the start, at random or
     * by a change of language. Changed only on the server.
     */
    #[Locked]
    public bool $authorChosenByHand = false;

    public string $categoryId = '';

    /** @var array<int|string, mixed> */
    public array $tagIds = [];

    /**
     * The author's answer in each rating group: group id => option id, '' for none.
     *
     * @var array<int|string, mixed>
     */
    public array $authorAnswers = [];

    public string $publicationMode = 'now';

    /** The date and time to publish at, as the date field holds it (Y-m-d\TH:i), in the application's time zone. */
    public string $publishAt = '';

    /**
     * A photo chosen from the computer, picked or dropped, as Livewire's
     * upload leaves it: stored the moment it arrives, never kept for Save.
     *
     * @var TemporaryUploadedFile|null
     */
    public $photo = null;

    /** Where a new photo comes from: the computer, or a link. */
    public string $imageSource = 'upload';

    /**
     * A link, imported once it is complete: a direct link to an image is
     * taken as it is; any other — a public post on a site, a page with a
     * preview image — gives its picture. One field, as the site's own upload
     * form has: which kind it is, the link itself says.
     */
    public string $imageUrl = '';

    /** The plan the photo is kept on: the one edited, or the Draft a new publication made for its first photo; 0 for none yet. */
    #[Locked]
    public int $planId = 0;

    /** Whether the plan writes comments for a post already published, so holds no post of its own (StudioPlanKind::Boost). */
    #[Locked]
    public bool $boost = false;

    /** The plan's lock_version as the editor last read or wrote it. */
    #[Locked]
    public int $lockVersion = 0;

    /** The time zone the form's date was drawn in (zone()); none until it is drawn. */
    #[Locked]
    public string $timeZone = '';

    /**
     * The moment the date as drawn stands for, in UTC: kept while the field
     * still shows it, so an hour the clocks repeat — which reads two ways —
     * never moves on a save.
     */
    #[Locked]
    public ?string $drawnPublishAt = null;

    /** The source and address an image was last imported from, so the same one is never fetched twice running. */
    #[Locked]
    public string $importedFrom = '';

    /** The upload last stored, so an upload reported twice is stored once. */
    #[Locked]
    public string $keptUpload = '';

    /**
     * The still of the video a link just gave the draft, as its page shows
     * it: in the photo's place while the video is fetched and processed, for
     * this editor alone — the poster processing makes takes its place.
     */
    #[Locked]
    public ?string $linkedVideoStill = null;

    /** The file name of the photo the last one replaced, while the editor stays open. */
    #[Locked]
    public ?string $replacedPhoto = null;

    /**
     * The media kept on this page last: its post's request, once it has
     * written the title options, goes on to the thread (postWritten()).
     * Media found on the plan when the page opens goes on to nothing.
     */
    #[Locked]
    public ?int $keptMediaId = null;

    /** Whether Write the thread again is asking before the new thread replaces the discussion. */
    #[Locked]
    public bool $confirmingThread = false;

    /** The discussion as Write the thread again's question showed it: what the answer is about. */
    #[Locked]
    public ?string $threadAskedAbout = null;

    /**
     * The final title and description the administrator gave — typed, or an
     * option chosen — in a language the post has no more, by field: the text
     * and the language it was given in. Never replaced by a post written
     * again; said by the page while its field still holds that text
     * (rememberTextsIn()).
     *
     * @var array<string, array{text: string, language: string}>
     */
    #[Locked]
    public array $ownTexts = [];

    /** The post's language before the one being chosen, within the request that chooses it. */
    private ?string $languageBefore = null;

    /**
     * This page among the editors open on the plan — one tab's: the one
     * whose own language saves it may go on from (saveLanguageAfter()).
     */
    #[Locked]
    public string $pageKey = '';

    /**
     * The post's language as the draft was drawn: offered to be chosen back
     * even once another is saved in its place and the site no longer offers
     * it (languageOptions()).
     */
    #[Locked]
    public string $drawnLanguage = '';

    /** The search over the Personas offered as the author. Not part of the draft. */
    public string $authorSearch = '';

    /** The search over the tags offered. Not part of the draft. */
    public string $tagSearch = '';

    /**
     * The draft as saved, keyed as the browser compares it.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $saved = [];

    public static function canAccess(array $parameters = []): bool
    {
        return StudioPlanResource::canAccess();
    }

    /** Every page drawn is a page of its own, whatever plan it is on. */
    public function mountEditsStudioPlan(): void
    {
        $this->pageKey = Str::random(32);
    }

    /**
     * Shows a step; nothing is saved and nothing typed is lost. The
     * discussion's editor, drawn once and kept hidden, is told it is on
     * screen again, so it can look whether what it waited for is there now.
     */
    public function goToStep(mixed $step): void
    {
        if (! is_string($step) || ! array_key_exists($step, $this->steps())) {
            return;
        }

        if ($step === 'discussion' && $this->step !== 'discussion' && $this->planId !== 0) {
            $this->dispatch(StudioPlanDiscussionEditor::SHOWN_EVENT, planId: $this->planId)->to(StudioPlanDiscussionEditor::class);
        }

        $this->step = $step;
    }

    /**
     * Edit on the final publication card, or a problem the approval preflight
     * found: the step — and the Post step's tab — that holds it.
     */
    public function editPart(mixed $part): void
    {
        [$step, $tab] = match ($this->boost && in_array($part, ['image', 'texts'], true) ? null : $part) {
            'image', 'texts' => ['post', 'texts'],
            'votes' => ['post', 'votes'],
            'discussion' => ['discussion', null],
            'publication' => ['publication', null],
            default => [null, null],
        };

        if ($step !== null) {
            $this->goToStep($step);
            $this->showPostTab($tab);
        }
    }

    /** Shows one of the Post step's tabs; nothing is saved and nothing typed is lost. */
    public function showPostTab(mixed $tab): void
    {
        if ($tab === 'texts' || $tab === 'votes') {
            $this->postTab = $tab;
        }
    }

    /** Continue: from the Post step's texts to its votes, as the prototype goes, and on to the next step from there. */
    public function nextStep(): void
    {
        if ($this->step === 'post' && $this->postTab === 'texts') {
            $this->postTab = 'votes';

            return;
        }

        $this->goToStep($this->stepAt(1));
    }

    /**
     * Goes on where the step was asked to — a step, `next` or `previous` — once
     * the Discussion step's comment votes are saved or discarded.
     */
    #[On(StudioPlanDiscussionVotesEditor::STEP_EVENT)]
    public function stepTo(mixed $step): void
    {
        match ($step) {
            'next' => $this->nextStep(),
            'previous' => $this->previousStep(),
            default => $this->goToStep($step),
        };
    }

    /** Back: from the Post step's votes to its first tab, and from the Discussion step to the post's votes — a boost's as a publication's. */
    public function previousStep(): void
    {
        if ($this->step === 'post' && $this->postTab === 'votes') {
            $this->postTab = 'texts';

            return;
        }

        if ($this->step === 'discussion') {
            $this->postTab = 'votes';
        }

        $this->goToStep($this->stepAt(-1));
    }

    /**
     * The editor's steps for this plan: every one for a publication; for a
     * boost, which has no post of its own to write, Post — the post it
     * targets as it is now, and the votes on it and the answers to its
     * questions — then Discussion and Publication.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    protected function steps(): array
    {
        return $this->boost ? self::BOOST_STEPS : self::STEPS;
    }

    /**
     * Every step any plan's editor has: where a vote editor, asked to leave
     * with a change not saved, may be asked to go.
     *
     * @return list<string>
     */
    public static function stepKeys(): array
    {
        return array_keys(self::STEPS + self::BOOST_STEPS);
    }

    /**
     * The time zone the browser says it is in: dates are shown and typed in
     * it from now on — whoever may manage plans only. The date in the field
     * keeps its moment, saved or typed, written again in the new zone, and
     * what it is compared with is the saved date in that zone too, so
     * nothing reads as changed that was not, and nothing typed moves; the
     * parts of the page drawn by others are told.
     */
    public function useZone(mixed $zone): void
    {
        if (! StudioPlanResource::canAccess()) {
            return;
        }

        // Read in the zone it was drawn or typed in, before another is taken.
        $typed = $this->publicationMode === StudioPlanPublicationMode::AtDate->value ? $this->draftDate() : null;
        $before = $this->zone();
        AdminTimeZone::remember($zone);

        // Only the zone this browser says, once it is one, and another than the form's.
        if (AdminTimeZone::current() !== $zone || $zone === $before) {
            return;
        }

        $this->timeZone = AdminTimeZone::current();

        // What the field stands for is what was typed: written again in the new zone, it may read as another
        // moment does in an hour the clocks repeat, and is never taken for it.
        if ($typed !== null) {
            $this->publishAt = $this->dateInput($typed);
            $this->drawnPublishAt = $typed->utc()->toIso8601String();
        }

        $plan = $this->planId !== 0 ? StudioPlan::query()->find($this->planId) : null;

        if ($plan !== null) {
            $this->saved = $this->savedValuesOf(StudioPlanData::of($plan));
        }

        $this->dispatch(AdminTimeZone::EVENT);
    }

    /**
     * A photo from the computer is checked as soon as it arrives, then stored
     * and analysed; a video or an animated GIF is checked, stored and handed
     * to the media queue, which processes, rates and analyses it. A wrong
     * file is said by the drop zone and stores nothing.
     */
    public function updatedPhoto(): void
    {
        $this->imageSource = 'upload';
        $this->resetErrorBag(['photo', 'imageUrl']);

        try {
            $this->validateOnly('photo', $this->imageRules(), $this->imageMessages());
        } catch (ValidationException $exception) {
            $this->photo = null;

            throw $exception;
        }

        $photo = $this->photo;
        $this->photo = null;

        if (! $photo instanceof TemporaryUploadedFile || $photo->getFilename() === $this->keptUpload) {
            return;
        }

        $this->keptUpload = $photo->getFilename();

        if (self::isVideoFile($photo)) {
            $this->keepVideo($photo);

            return;
        }

        $this->keepPhoto('photo', $photo, ImageInputSource::Upload);
    }

    /**
     * Draws the editor again while the draft's video is on its way, so its
     * poster, or its failure, shows once processing has settled it.
     */
    public function refreshPhoto(): void {}

    /**
     * Switching the source keeps nothing of the other one's, and no error of
     * it — and starts afresh: an address that failed before, whose Try again
     * went with its error, can be given again.
     */
    public function updatedImageSource(): void
    {
        // A link of any kind is one source; "post", as an older page sends it, is that link too.
        $this->imageSource = in_array($this->imageSource, ['link', 'post'], true) ? 'link' : 'upload';
        $this->resetErrorBag(['photo', 'imageUrl']);
        $this->importedFrom = '';
    }

    /**
     * Imports what a link brings — a picture's, a video file's, a post's on X
     * or a page's on one of yt-dlp's sites — once the browser finds the
     * address complete, read the way the site's own upload form reads it
     * (ResolveMediaLinkAction): a picture is downloaded through the safe
     * client and stored as the photo, the temporary file always removed; a
     * video is handed to the media queue, which fetches and processes it.
     * The same address is never fetched twice running.
     */
    public function importImage(mixed $source = 'link'): void
    {
        $field = 'imageUrl';
        $url = trim($this->imageUrl);

        $this->imageSource = 'link';
        $this->imageUrl = $url;
        $this->resetErrorBag(['photo', 'imageUrl']);

        if ($url === '' || $url === $this->importedFrom) {
            return;
        }

        $this->validateOnly($field, $this->imageRules(), $this->imageMessages());
        $this->importedFrom = $url;
        $kept = false;
        $direct = app(ImportProviderDetector::class)->detect($url) === 'direct_image';

        try {
            $resolved = $this->resolveLink($url);

            if ($resolved === null) {
                return;
            }

            if ($resolved->videoUrl !== null) {
                $kept = $this->keepLinkedVideo($resolved->videoUrl, $url, $resolved->previewStill());

                return;
            }

            $imageUrl = (string) $resolved->imageUrl;
            // A link that named no picture, tried as one's: an image CDN's address.
            $guessed = ! $direct && $imageUrl === $url;

            $importer = app(StoreImportedImageAction::class);

            try {
                $file = $importer->download($imageUrl);
            } catch (UrlImportDisabledException) {
                $this->addError($field, 'Importing from links is switched off in Project settings.');

                return;
            } catch (ImportDomainBlockedException) {
                $this->addError($field, self::BLOCKED_SITE);

                return;
            } catch (UnsafeImportUrlException $exception) {
                $this->addError($field, self::addressRefused($exception));

                return;
            } catch (Throwable $exception) {
                report($exception);
                $this->addError($field, match (true) {
                    $direct => 'No image could be downloaded from this link. Use a link to a JPEG, PNG or WebP file, or to a public post.',
                    $guessed => 'No image was found in this post. It may be private, or the site may not share it.',
                    default => 'The post’s image couldn’t be downloaded. Try again, or upload the file.',
                });

                return;
            }

            try {
                $kept = $this->keepPhoto($field, $file, ImageInputSource::UrlImport, $url);
            } finally {
                $importer->cleanup($file);
            }
        } finally {
            // A try that kept nothing — failed, or refused by a draft changed
            // meanwhile — is forgotten here as in the browser, so the same
            // address given again is fetched again, not answered with nothing.
            if (! $kept) {
                $this->importedFrom = '';
                $this->dispatch('rg-studio-import-failed', source: 'link');
            }
        }
    }

    /** Imports the same address again, after a try that failed. */
    public function retryImport(): void
    {
        if ($this->imageSource === 'upload') {
            return;
        }

        $this->importedFrom = '';
        $this->importImage('link');
    }

    /**
     * Takes the photo off the plan at once, released to the media lifecycle
     * — the way a new one replaces it — and its analysis out of view.
     */
    public function removePhoto(): void
    {
        $plan = $this->planId !== 0 ? StudioPlan::query()->find($this->planId) : null;

        if ($plan === null) {
            if ($this->planId !== 0) {
                $this->refusePhoto(CannotManageStudioPlanException::becausePlanIsGone(), 'removed');
            }

            return;
        }

        try {
            app(RemoveStudioPlanImageAction::class)->handle($this->admin(), $plan, $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refusePhoto($exception, 'removed');

            return;
        }

        $this->movedVersion($plan->lock_version);
        $this->forgetPhotoInputs();
        $this->importedFrom = '';
        $this->replacedPhoto = null;
        $this->linkedVideoStill = null;
        $this->keptMediaId = null;
        $this->dispatch('rg-studio-photo-kept', saved: false);
        $this->toast('Photo removed from this draft', 'info');
    }

    /**
     * The administrator's word on whether the draft's photo is SFW or NSFW:
     * set on the photo, and on the post made from it, and never changed by
     * the classifiers after.
     */
    public function setPhotoContentRating(mixed $rating, mixed $photoId): void
    {
        $rating = is_string($rating) ? ContentRating::tryFrom($rating) : null;
        $plan = $this->planId !== 0 ? StudioPlan::query()->find($this->planId) : null;

        if ($plan === null || ! in_array($rating, ContentRating::moderatorChoices(), true)) {
            return;
        }

        // The photo the editor showed, on a plan still being drafted: one
        // replaced meanwhile, or a plan already approved or run, is not rated
        // unseen — a post made from it would take the rating with no one
        // having looked.
        if ($plan->status !== StudioPlanStatus::Draft || $plan->image_asset_id === null || ! is_numeric($photoId) || (int) $photoId !== $plan->image_asset_id) {
            $this->toast('The photo changed meanwhile, so nothing was rated.', 'error');

            return;
        }

        if (! $this->admin()->can('manage-studio-plans')) {
            $this->toast('You may not rate this photo.', 'error');

            return;
        }

        try {
            app(RateMediaContentAction::class)->handle($this->admin(), $plan->imageAsset, $rating);
        } catch (CannotModeratePostException) {
            $this->toast('You may not rate this photo.', 'error');

            return;
        }

        $this->toast('Photo marked '.$rating->label());
    }

    /**
     * A text suggestion used from the Post step (StudioPlanTextSuggestionsCard)
     * becomes the draft's final title or description, as typing it would —
     * No description an empty one: nothing is saved, and the other field
     * stays as it is.
     */
    #[On('use-studio-suggestion')]
    public function useSuggestion(mixed $field, mixed $text): void
    {
        if (! is_string($text)) {
            return;
        }

        match ($field) {
            'title' => $this->postTitle = $text,
            'description' => $this->postDescription = $text,
            default => null,
        };

        // A title chosen is the administrator's: Generate post leaves it, as one typed.
        if ($field === 'title' && $this->planId !== 0) {
            session()->forget(self::FILLED_TITLE_SESSION.'.'.$this->planId);
        }
    }

    /**
     * The post's request for the media kept here, or Generate post's, wrote
     * the title options (StudioPlanTextSuggestionsCard::WRITTEN_EVENT): the
     * thread is asked for now — written for the title typed or chosen, or
     * else for the first option this request wrote, put in the draft as
     * choosing it would; a title an earlier Generate post put in, still as
     * it put it — kept on the server (FILLED_TITLE_SESSION), forgotten once
     * a title is chosen — gives way to the new first option. Only a batch of
     * the media and the analysis the plan has now is taken. A discussion with
     * comments is replaced only when Generate post asked first: its word is
     * the card's, kept on the server for this attempt
     * (StudioPlanTextSuggestionsCard::REPLACES_SESSION), never taken from the
     * browser — or, for the post written again in a language just chosen
     * (StudioPlanTextSuggestionsCard::rewritingFor()), when nobody changed
     * the discussion since its thread was taken in
     * (StudioPlanThreadQuery::untouched()); one changed is left as it is,
     * with Write the thread in its language, which asks first. Nothing goes on
     * when the options were written in another language than the post's
     * now, or the title is an option of one written in another — or, for the
     * post written again, the administrator's own given in the language
     * before (`ownTexts`): a thread is never written for a title in another
     * language than its own.
     */
    #[On(StudioPlanTextSuggestionsCard::WRITTEN_EVENT)]
    public function postWritten(mixed $planId, mixed $attemptId): void
    {
        $plan = is_numeric($planId) && (int) $planId === $this->planId && $this->planId !== 0 ? StudioPlan::query()->find($this->planId) : null;

        if ($plan === null || ! $plan->isDraft() || ! is_string($attemptId) || ! Str::isUuid($attemptId)) {
            return;
        }

        // Each word is this attempt's alone, taken whatever comes of it.
        $replaces = StudioPlanTextSuggestionsCard::replacingConfirmed((int) $plan->id, $attemptId, StudioPlanDiscussionEditor::discussionFingerprint((int) $plan->id));
        $rewritten = StudioPlanTextSuggestionsCard::rewritingFor((int) $plan->id, $attemptId, $this->pageKey);
        $threads = app(StudioPlanThreadQuery::class);
        $hasComments = $plan->discussionNodes()->exists();
        // The thread taken in, written in a language the post no longer has and not kept as is for its own.
        $inOtherLanguage = $hasComments && $threads->takenIn($plan)['otherLanguage'] !== null;
        // Replaced unasked only by the post written again, only while nobody changed it since it was taken in.
        $replacesUntouched = ! $replaces && $rewritten && $inOtherLanguage && $threads->untouched($plan);
        $keepsComments = $hasComments && ! $replaces && ! $replacesUntouched;

        // Nothing written into the draft either, but for the post written again in a language just chosen,
        // whose first option still takes the place of a title nobody gave.
        if ($keepsComments && ! $rewritten) {
            $this->toast('The post is written. Its discussion has comments, so no thread was written: write it again on the Discussion step.', 'info');

            return;
        }

        // Only for the media and the analysis the plan has now: a request of media replaced, or of an
        // analysis written again since, writes nothing into the draft.
        $context = StudioPostTextContext::of($plan->image_asset_id, StudioPlanImageAnalysis::query()->where('studio_plan_id', $plan->id)->first());
        $batches = StudioPlanTextGeneration::query()
            ->where('studio_plan_id', $plan->id)
            ->where('source_image_asset_id', $plan->image_asset_id)
            ->where('status', StudioPostTextGenerationStatus::Completed)
            ->orderByDesc('id')
            ->get();
        $batch = $batches->firstWhere('attempt_id', $attemptId);
        $first = is_array($batch?->titles) ? ($batch->titles[0] ?? null) : null;
        $language = $this->postLanguage !== '' ? $this->postLanguage : $plan->language;

        if ($batch === null || $context === null || ! $batch->isFor($context->imageAssetId, $context->analysisHash)
            || ! is_string($first) || trim($first) === '') {
            return;
        }

        // Written in the language the post had: never goes on. A language saved is written in again by the card
        // once it settles; one whose save was refused is the administrator's to write in.
        if ($batch->writtenInOtherLanguage($language)) {
            $this->toast('The post was written in '.StudioLanguage::name($batch->writtenLanguage()).', and its language is '.StudioLanguage::name($language).' now, so no thread was written: '
                .($plan->language === $language ? 'the post is written again in '.StudioLanguage::name($language).'.' : 'Generate post again to write it in '.StudioLanguage::name($language).'.'), 'info');

            return;
        }

        $title = trim($this->postTitle);
        $earlier = $batches->reject(fn (StudioPlanTextGeneration $other): bool => $other->is($batch));
        // The title an earlier Generate post put in, still as it put it: neither typed over nor chosen since.
        $filledIn = $title !== '' && session(self::FILLED_TITLE_SESSION.'.'.$plan->id) === $title;

        if ($title !== '' && ! $filledIn && $earlier->contains(fn (StudioPlanTextGeneration $other): bool => $other->writtenInOtherLanguage($language)
            && is_array($other->titles) && in_array($title, array_map(trim(...), array_filter($other->titles, is_string(...))), true))) {
            $this->toast('The post is written. Its title is an option written in another language, so no thread was written: choose a title in '.StudioLanguage::name($language).', then Write the thread again.', 'info');

            return;
        }

        $name = StudioLanguage::name($language);

        if ($title === '' || $filledIn) {
            $this->postTitle = $first;
            session()->put(self::FILLED_TITLE_SESSION.'.'.$plan->id, $first);
        } elseif ($rewritten && ($given = $this->ownTextLanguage('title')) !== null) {
            $this->toast('The post is written in '.$name.'. Its title is still the one you gave in '.StudioLanguage::name($given).', so no thread was written: choose or type a title in '.$name.' first.', 'info');

            return;
        }

        // A thread in the post's language already, kept as is for it, or written by hand is no thread to pay
        // for again; one in another language changed since it was taken in is the administrator's to replace.
        if ($keepsComments) {
            $this->toast($inOtherLanguage
                ? 'The post is written in '.$name.'. Its discussion was changed since its thread was written, so it wasn’t replaced: Write the thread in '.$name.' replaces it once you confirm.'
                : 'The post is written in '.$name.'. Its discussion stays as it is.', 'info');

            return;
        }

        // A thread on its way in the language before, or from the analysis before, could never be taken
        // in: ended, so the thread in the post's language is asked for at once.
        if ($rewritten) {
            try {
                app(EndOutdatedStudioThreadsAction::class)->handle($this->admin(), $plan);
            } catch (CannotManageStudioPlanException) {
                return;
            }
        }

        // An unchanged discussion replaced unasked stays one the thread may replace only while it is unchanged:
        // asked again when the thread is taken in.
        $this->askForThread(whileUntouched: $replacesUntouched);
    }

    /**
     * The language the final title or description was given in by the
     * administrator, while the field still holds that text and the post is
     * in another language (`ownTexts`); none otherwise.
     */
    private function ownTextLanguage(string $field): ?string
    {
        $kept = $this->ownTexts[$field] ?? null;
        $text = trim($field === 'title' ? $this->postTitle : $this->postDescription);

        return $kept !== null && $text !== '' && $kept['text'] === $text && $kept['language'] !== $this->postLanguage ? $kept['language'] : null;
    }

    /**
     * Write the thread again — in the post's language, named on the button
     * once the thread is in another — offered once the post's title,
     * description or language changed after its thread was written: asks
     * first when the discussion has comments, since the new thread replaces
     * them all. While the post's request is on its way — the post written
     * again in a language just chosen, Write again — the thread waits for it:
     * written from the analysis that request replaces, it could never be
     * taken in.
     */
    public function writeThreadAgain(): void
    {
        $this->confirmingThread = false;
        $plan = $this->planId !== 0 ? StudioPlan::query()->with('imageAnalysis')->find($this->planId) : null;

        if ($plan === null || ! $plan->isDraft()) {
            return;
        }

        if ($plan->imageAnalysis !== null && $plan->imageAnalysis->isFor($plan->image_asset_id) && $plan->imageAnalysis->isUnderway(CarbonImmutable::now())) {
            $this->toast('The post is being written from its media. Its thread is written once it is.', 'info');

            return;
        }

        if ($plan->discussionNodes()->exists()) {
            $this->confirmingThread = true;
            $this->threadAskedAbout = StudioPlanDiscussionEditor::discussionFingerprint((int) $plan->id);

            return;
        }

        $this->askForThread();
    }

    /**
     * The answer to the question Write the thread again asked, and only that
     * — for the comments it showed: a comment saved meanwhile asks again,
     * with the discussion as it is now.
     */
    public function confirmThread(): void
    {
        if (! $this->confirmingThread) {
            return;
        }

        $this->confirmingThread = false;
        $askedAbout = $this->threadAskedAbout;
        $this->threadAskedAbout = null;

        if ($askedAbout === null || ! hash_equals($askedAbout, StudioPlanDiscussionEditor::discussionFingerprint($this->planId))) {
            $this->toast('The discussion changed meanwhile, so nothing was asked for: look at it again before its comments are replaced.', 'info');
            $this->writeThreadAgain();

            return;
        }

        $this->askForThread();
    }

    public function closeThreadConfirmation(): void
    {
        $this->confirmingThread = false;
        $this->threadAskedAbout = null;
    }

    /**
     * The thread asked for from the post as it is saved — the discussion's
     * editor asks, without asking again, on the word this page keeps on the
     * server for the plan (StudioPlanDiscussionEditor::confirmFor()): what
     * the thread is written from as the page holds it — the final title and
     * description, a title just chosen among them, the author, the date and
     * the language — is saved first, alone
     * (saveWhatTheThreadIsWrittenFrom()), and the thread asked for once it
     * is. A discussion replaced unasked because nobody changed
     * it is so only while that stays true (`whileUntouched`): asked again
     * when the thread is taken in.
     */
    private function askForThread(bool $whileUntouched = false): void
    {
        // Comments for a published post are asked for on their Discussion step alone, never unasked from here.
        if ($this->boost || ! $this->saveWhatTheThreadIsWrittenFrom()) {
            return;
        }

        StudioPlanDiscussionEditor::confirmFor($this->planId, $whileUntouched);
        $this->threadConfirmed();
    }

    /**
     * What the thread is written from, saved as the page holds it — the
     * final title and description, the author (whom the thread never gives
     * a comment), when the post is published (which its comments' times
     * follow) and its language — with the rest of the plan as it is saved,
     * through UpdateStudioPlanAction against the version the page holds, so
     * the thread is written for the post as it is on the page: the category,
     * the tags, the source and the answers typed and not saved yet stay so,
     * for Save draft. Said in a toast, so nothing is saved unseen. A refusal
     * is said as every one on the page is; what the plan's rules refuse is
     * said by its field, on the step that holds it. Whether the thread may be
     * asked for now.
     *
     * @throws ValidationException keyed as the editor's fields
     */
    private function saveWhatTheThreadIsWrittenFrom(): bool
    {
        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->refusePart(CannotManageStudioPlanException::becausePlanIsGone(), 'what the thread is written from');

            return false;
        }

        // Checked as Save draft checks it, said by its fields.
        $draft = $this->validateDraft();
        $saved = StudioPlanData::of($plan)->normalized();
        $thread = fn (StudioPlanData $data): array => [
            $data->authorUserId,
            $data->title,
            $data->description,
            $data->publicationMode,
            $data->publicationMode === StudioPlanPublicationMode::AtDate ? $data->publishAt?->utc()->toIso8601String() : null,
            $data->language,
        ];

        if ($thread($draft) === $thread($saved)) {
            return true;
        }

        try {
            app(UpdateStudioPlanAction::class)->handle($this->admin(), $plan, new StudioPlanData(
                authorUserId: $draft->authorUserId,
                title: $draft->title,
                description: $draft->description,
                sourceUrl: $saved->sourceUrl,
                categoryId: $saved->categoryId,
                tagIds: $saved->tagIds,
                authorAnswerOptionIds: $saved->authorAnswerOptionIds,
                publicationMode: $draft->publicationMode,
                publishAt: $draft->publishAt,
                language: $draft->language,
            ), $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refusePart($exception, 'what the thread is written from');

            return false;
        } catch (ValidationException $exception) {
            $this->step = $this->stepOf((string) array_key_first($exception->errors())) ?? $this->step;
            $this->postTab = $this->step === 'post' ? 'texts' : $this->postTab;

            throw $exception;
        }

        $this->movedVersion($plan->lock_version);
        $this->savedInPart($plan);
        $this->toast('The title, description, author and date were saved, as the thread is written for them. Anything else not saved yet is still to save.', 'info');

        return true;
    }

    /**
     * Says to the discussion's editor to write the thread this page asked
     * for, with the word it kept for it — or, with none kept, as Generate
     * tree does, asking before it replaces anything.
     */
    protected function threadConfirmed(): void
    {
        $this->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $this->planId, confirmed: StudioPlanDiscussionEditor::confirmationFor($this->planId) ?? false);
    }

    /**
     * Saves the draft, then goes on as `then` asks: Generate tree
     * (`generate`), a thread on the word the page kept for it (`thread` —
     * Generate post's and Write the thread again's own save what the thread
     * is written from alone, saveWhatTheThreadIsWrittenFrom()), Generate post
     * (`post`), or the title and description options (`suggest`).
     */
    abstract public function save(mixed $then = null): void;

    /** Chooses a living Persona as the author, by hand (`authorChosenByHand`). */
    public function chooseAuthor(mixed $id): void
    {
        $author = is_numeric($id) ? app(PersonasQuery::class)->choosable((int) $id) : null;

        if ($author === null) {
            $this->addError('authorUserId', 'Choose a persona as the author.');

            return;
        }

        $this->authorUserId = (string) $author->id;
        $this->authorChosenByHand = true;
        $this->authorSearch = '';
        $this->resetErrorBag('authorUserId');
    }

    /**
     * Pick at random: an active Persona whose own language the post's is as
     * the author, one that writes it besides only once none of those is left,
     * and any other active one only once nobody writes it (randomActiveId()) —
     * never the one chosen now.
     */
    public function pickRandomAuthor(): void
    {
        $personas = app(PersonasQuery::class);
        $current = $this->authorUserId !== '' ? [(int) $this->authorUserId] : [];
        $id = $personas->randomActiveId($this->postLanguage, $current) ?? $personas->randomActiveId(null, $current);

        if ($id === null) {
            $this->addError('authorUserId', 'There is no other active persona to pick.');

            return;
        }

        $this->chooseAuthor($id);
        $this->authorChosenByHand = false;
    }

    /**
     * A language chosen in the combobox, sent as a call carrying it: taken as
     * the field's change is (updatedPostLanguage()) — unless the request
     * carried the field's change already, as it does but when an answer to an
     * earlier request took it back in the browser meanwhile.
     */
    public function chooseLanguage(mixed $language): void
    {
        if (! is_string($language) || $language === '' || $language === $this->postLanguage) {
            return;
        }

        $this->updatingPostLanguage();
        $this->postLanguage = $language;
        $this->updatedPostLanguage();
    }

    /** The language the post had before the one being chosen: what the texts typed or chosen until then are in. */
    public function updatingPostLanguage(): void
    {
        $this->languageBefore = $this->postLanguage;
    }

    /**
     * Another language for the post — a publication's: what it has of the
     * administrator's own in its final title and description is marked as
     * written in the language before (rememberTextsIn()), its author follows
     * the language (followLanguage()), and the language is saved on the plan
     * at once, alone (saveChosenLanguage()) — whereupon the post is written
     * again in it once it has settled (StudioPlanTextSuggestionsCard). A
     * boost's language is saved with the rest of its draft, as before.
     */
    public function updatedPostLanguage(): void
    {
        if ($this->boost) {
            return;
        }

        $this->rememberTextsIn($this->languageBefore ?? $this->postLanguage);
        $this->followLanguage();
        $this->saveChosenLanguage();
    }

    /**
     * Saves the language just chosen on the plan, alone — the rest of the
     * plan as it is saved, whatever is typed staying as typed and unsaved —
     * through SetStudioPlanLanguageAction against the version this editor
     * holds, which it then takes, saying so to the page's other editors. The
     * post's card is told (StudioPlanTextSuggestionsCard::LANGUAGE_EVENT): it
     * writes the post again in the language once it has settled. A
     * new publication with no plan yet saves it with its first media
     * (keepChosenLanguage()). A save refused — somebody else saved meanwhile,
     * the plan was deleted or closed — is said the way the page says every
     * refusal, the language staying chosen and unsaved.
     */
    private function saveChosenLanguage(): void
    {
        if ($this->planId === 0 || $this->postLanguage === '') {
            return;
        }

        $saves = self::LANGUAGE_SAVES_CACHE.':'.$this->planId.':'.$this->pageKey;

        // One of this page's language saves at a time, so each finds the ones before it kept.
        try {
            Cache::lock($saves.':lock', 10)->block(5, fn () => $this->saveLanguageAfter($saves));
        } catch (LockTimeoutException) {
            $this->saveLanguageAfter($saves);
        }
    }

    /**
     * The language saved from the version this page holds — or, when this
     * very page has saved the language since and the browser dropped what it
     * answered for a later request sent from the page as it was before
     * (Livewire lets a live field's request take the place of one on its
     * way), from the version the last of those saves left: they are this
     * page's own, kept by plan and page (`pageKey`, LANGUAGE_SAVES_CACHE)
     * from version to version, so they never stand in its way. Any other
     * write since — another tab's, another administrator's — is no save of
     * this page's, and is refused as every conflict is. The page takes the
     * version it reaches, says the move from the one it held to the page's
     * other editors, and tells the post's card again.
     */
    private function saveLanguageAfter(string $saves): void
    {
        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->refusePart(CannotManageStudioPlanException::becausePlanIsGone(), 'the language');

            return;
        }

        /** @var array<int, int> $own */
        $own = $this->pageKey !== '' ? (array) Cache::get($saves, []) : [];
        $from = $this->lockVersion;
        $version = $from;

        while (isset($own[$version]) && $own[$version] > $version) {
            $version = $own[$version];
        }

        try {
            $written = app(SetStudioPlanLanguageAction::class)->handle($this->admin(), $plan, $this->postLanguage, $version);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refusePart($exception, 'the language');

            return;
        } catch (ValidationException $exception) {
            $this->addError('language', (string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->resetErrorBag('language');

        if ($written) {
            $own[$version] = $plan->lock_version;

            if ($this->pageKey !== '') {
                Cache::put($saves, $own, self::LANGUAGE_SAVES_SECONDS);
            }
        }

        // Where this page's own saves have brought the plan: nothing else written since.
        $reached = $written ? $plan->lock_version : $version;

        // The plan in that language already, at a version neither this page holds nor its own saves left:
        // somebody else saved it since — said as a conflict, as a save of anything else would be.
        if (! $written && $plan->lock_version !== $reached) {
            $this->refusePart(CannotManageStudioPlanException::becausePlanChanged(), 'the language');

            return;
        }

        if ($reached === $from) {
            return;
        }

        $this->lockVersion = $reached;
        $this->savedInPart($plan);

        // Said to the page's other editors one save at a time, as each was made, from the version they still
        // hold: however many of this page's own saves the browser never heard of, each is one move — said as a
        // language save, which the page may have made again before an editor hears of this one (`language`).
        for ($at = $from; isset($own[$at]) && $own[$at] > $at && $at < $reached; $at = $own[$at]) {
            $this->dispatch(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $this->planId, previous: $at, current: $own[$at], source: 'editor', language: true);
        }

        $this->dispatch(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $this->planId, language: $plan->language)->to(StudioPlanTextSuggestionsCard::class);
    }

    /**
     * Says why a part of the post saved alone — the language just chosen, or
     * the texts a thread is written for — was not saved, keeping it as typed
     * until Save draft or Reload: a draft somebody else saved meanwhile as
     * every conflict on the page is said.
     */
    abstract protected function refusePart(CannotManageStudioPlanException $exception, string $part): void;

    /**
     * Marks the final title and description the administrator gave — typed,
     * or an option chosen — as written in the language the post had until
     * now: they stay as they are, and the page says they are in that
     * language (`ownTexts`) while the field still holds them and the post is
     * in another. A title Generate post put in, still as it put it, is not
     * the administrator's: the post written again in the new language puts
     * its own first option in its place. Back in their own language, they
     * are marked no more. Each text is kept as the browser compares it with
     * the field (ownText()).
     */
    private function rememberTextsIn(string $before): void
    {
        $title = self::ownText($this->postTitle);
        $filledIn = $this->planId !== 0 && session(self::FILLED_TITLE_SESSION.'.'.$this->planId) === $title;

        foreach (['title' => $filledIn ? '' : $title, 'description' => self::ownText($this->postDescription)] as $field => $text) {
            $kept = $this->ownTexts[$field] ?? null;

            if ($text === '') {
                unset($this->ownTexts[$field]);

                continue;
            }

            // The same text keeps the language it was given in; another was given in the language before.
            $language = $kept !== null && $kept['text'] === $text ? $kept['language'] : $before;

            if ($language === $this->postLanguage || $language === '') {
                unset($this->ownTexts[$field]);

                continue;
            }

            $this->ownTexts[$field] = ['text' => $text, 'language' => $language];
        }
    }

    /**
     * The final title and description the plan was saved with that are
     * options of a batch written in another language than the post's — and
     * of none written in its own — marked as written in that language, as a
     * language chosen marks them (rememberTextsIn()), so the page says so
     * when it is opened again.
     */
    protected function rememberSavedTextsOfOtherLanguages(StudioPlan $plan): void
    {
        if ($plan->isBoost()) {
            return;
        }

        $batches = StudioPlanTextGeneration::query()
            ->where('studio_plan_id', $plan->id)
            ->where('status', StudioPostTextGenerationStatus::Completed)
            ->whereNotNull('language')
            ->get(['id', 'language', 'titles', 'descriptions']);

        foreach (['title' => [self::ownText($this->postTitle), 'titles'], 'description' => [self::ownText($this->postDescription), 'descriptions']] as $field => [$text, $column]) {
            $among = fn (StudioPlanTextGeneration $batch): bool => $text !== '' && in_array($text, array_map(self::ownText(...), array_filter((array) $batch->{$column}, is_string(...))), true);
            $own = $batches->first(fn (StudioPlanTextGeneration $batch): bool => ! $batch->writtenInOtherLanguage($plan->language) && $among($batch));
            $other = $batches->first(fn (StudioPlanTextGeneration $batch): bool => $batch->writtenInOtherLanguage($plan->language) && $among($batch));

            if ($own === null && $other !== null) {
                $this->ownTexts[$field] = ['text' => $text, 'language' => (string) $other->language];
            }
        }
    }

    /**
     * A final title or description as the page compares it with its field,
     * the same here as in the browser (own-text.blade.php): without the
     * white space at either end that a browser's String.prototype.trim()
     * takes off — a non-breaking space or a line separator among it, which
     * PHP's trim() would leave.
     */
    private static function ownText(string $text): string
    {
        $space = '[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

        return (string) preg_replace("/^{$space}+|{$space}+\$/u", '', $text);
    }

    /**
     * Another language for the post: the author — saved or chosen and not
     * saved yet — gives way when StudioAuthorForLanguage says so, so the post
     * is its language's own from its author on — a Persona drawn for a
     * Russian post who also writes English never stays the author of an
     * English one — and the page says who. An author chosen by hand on this
     * page (`authorChosenByHand`) stays while it writes the language; the
     * one put in here is no choice by hand, and like any other is unsaved
     * until Save draft. A boost has no author here: its post has its own.
     */
    private function followLanguage(): void
    {
        $language = $this->postLanguage;

        if ($this->boost || $language === '' || ! is_numeric($this->authorUserId)) {
            return;
        }

        $saved = $this->saved['authorUserId'] ?? '';
        $author = app(StudioAuthorForLanguage::class)->replacement(
            (int) $this->authorUserId,
            $language,
            $this->authorChosenByHand,
            is_numeric($saved) ? (int) $saved : null,
            $this->planId !== 0 ? $this->planId : null,
        );

        if ($author === null) {
            return;
        }

        $this->chooseAuthor($author->id);
        $this->authorChosenByHand = false;
        $this->toast('Author changed to @'.$author->username.', who writes '.StudioLanguage::name($language).'.', 'info');
    }

    public function clearAuthor(): void
    {
        $this->authorUserId = '';
        $this->authorChosenByHand = false;
        $this->resetErrorBag('authorUserId');
    }

    public function addTag(mixed $id): void
    {
        $ids = $this->chosenTagIds();

        if (! is_numeric($id) || count($ids) >= PostContentRules::MOST_TAGS || ! Tag::query()->whereKey((int) $id)->exists()) {
            return;
        }

        $this->tagIds = array_values(array_unique([...$ids, (int) $id]));
        $this->tagSearch = '';
    }

    public function removeTag(mixed $id): void
    {
        $this->tagIds = array_values(array_filter($this->chosenTagIds(), fn (int $chosen): bool => $chosen !== (int) $id));
    }

    /** Puts every value of the draft back as saved; the author as saved is no choice made by hand on this page. */
    protected function fillDraft(StudioPlanData $data): void
    {
        $this->authorChosenByHand = false;
        $this->postTitle = (string) $data->title;
        $this->postDescription = (string) $data->description;
        $this->postLanguage = $data->normalized()->language ?? StudioLanguage::default();
        $this->drawnLanguage = $this->postLanguage;
        $this->sourceUrl = (string) $data->sourceUrl;
        $this->authorUserId = $data->authorUserId !== null ? (string) $data->authorUserId : '';
        $this->categoryId = $data->categoryId !== null ? (string) $data->categoryId : '';
        $this->tagIds = array_values(array_map(intval(...), $data->tagIds));
        // Every active group has its place, so a group with no answer reads
        // as “No answer” rather than as nothing at all.
        $this->authorAnswers = app(RatingConfigurationManager::class)->activeGroups()
            ->mapWithKeys(fn (RatingGroup $group): array => [$group->id => ''])
            ->replace(RatingOption::query()
                ->whereKey($data->authorAnswerOptionIds)
                ->pluck('id', 'rating_group_id')
                ->map(fn (mixed $id): string => (string) $id))
            ->all();
        $this->publicationMode = $data->publicationMode->value;
        $this->publishAt = $this->dateInput($data->publicationMode === StudioPlanPublicationMode::AtDate ? $data->publishAt : null);
        $this->drawnPublishAt = $data->publicationMode === StudioPlanPublicationMode::AtDate ? $data->publishAt?->utc()->toIso8601String() : null;
        $this->authorSearch = '';
        $this->tagSearch = '';
    }

    /**
     * A plan's values as the editor compares them: every value as text, and
     * each list of ids in ascending order.
     *
     * @return array<string, string>
     */
    protected function savedValuesOf(StudioPlanData $data): array
    {
        $ids = function (array $ids): string {
            $ids = array_map(intval(...), $ids);
            sort($ids);

            return implode(',', $ids);
        };

        return [
            'title' => (string) $data->title,
            'description' => (string) $data->description,
            'language' => (string) $data->normalized()->language,
            'sourceUrl' => (string) $data->sourceUrl,
            'authorUserId' => $data->authorUserId !== null ? (string) $data->authorUserId : '',
            'categoryId' => $data->categoryId !== null ? (string) $data->categoryId : '',
            'tagIds' => $ids($data->tagIds),
            'authorAnswers' => $ids($data->authorAnswerOptionIds),
            'publicationMode' => $data->publicationMode->value,
            'publishAt' => $this->dateInput($data->publicationMode === StudioPlanPublicationMode::AtDate ? $data->publishAt : null),
        ];
    }

    /**
     * What a plan's draft is, in one value: whether the texts and settings
     * differ from what was drawn.
     */
    protected static function fingerprintOf(StudioPlanData $data): string
    {
        return hash('sha256', json_encode($data->normalized()->toArray(), JSON_THROW_ON_ERROR));
    }

    /**
     * Checks the draft with the actions' own rules, each message by its field,
     * every text first put as the actions store it — and shows the first step
     * with something to fix.
     *
     * @throws ValidationException
     */
    protected function validateDraft(): StudioPlanData
    {
        $this->postTitle = (string) StudioPlanData::normalizedText($this->postTitle);
        $this->postDescription = (string) StudioPlanData::normalizedText($this->postDescription);
        $this->sourceUrl = (string) StudioPlanData::normalizedText($this->sourceUrl);

        try {
            // What the editor's own fields can hold, before the plan's rules.
            $this->validate([
                'authorUserId' => ['nullable', 'regex:/\A[0-9]{1,18}\z/'],
                'categoryId' => ['nullable', 'regex:/\A[0-9]{1,18}\z/'],
                'tagIds' => ['array'],
                'tagIds.*' => ['regex:/\A[0-9]{1,18}\z/'],
                'authorAnswers' => ['array'],
                'authorAnswers.*' => ['nullable', 'regex:/\A[0-9]{0,18}\z/'],
                'publicationMode' => ['required', Rule::enum(StudioPlanPublicationMode::class)],
                'publishAt' => ['nullable', 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s'],
            ], [
                'authorUserId.*' => 'Choose a persona as the author.',
                'categoryId.*' => 'Choose a category from the list.',
                'tagIds.*' => 'Choose tags from the list.',
                'authorAnswers.*' => 'Choose the author’s answers from the rating options.',
                'publicationMode.*' => 'Choose when to publish.',
                'publishAt.*' => 'Enter a date and time.',
            ]);

            $data = app(StudioPlanValidationRules::class)->validated($this->draftData());
            $this->postLanguage = (string) $data->language;

            return $data;
        } catch (ValidationException $exception) {
            $this->step = $this->stepOf((string) array_key_first($exception->errors())) ?? $this->step;
            $this->postTab = $this->step === 'post' ? 'texts' : $this->postTab;

            throw $exception;
        }
    }

    /** The draft, as the Content Studio actions take it. Checked by validateDraft() first. */
    protected function draftData(): StudioPlanData
    {
        $id = fn (string $value): ?int => $value !== '' ? (int) $value : null;
        $mode = StudioPlanPublicationMode::from($this->publicationMode);

        return new StudioPlanData(
            authorUserId: $id($this->authorUserId),
            title: $this->postTitle,
            description: $this->postDescription,
            sourceUrl: $this->sourceUrl,
            categoryId: $id($this->categoryId),
            tagIds: array_values(array_map(intval(...), $this->tagIds)),
            authorAnswerOptionIds: array_values(array_map(
                intval(...),
                array_filter($this->authorAnswers, fn (mixed $option): bool => $option !== '' && $option !== null),
            )),
            publicationMode: $mode,
            publishAt: $mode === StudioPlanPublicationMode::AtDate ? $this->draftDate() : null,
            language: $this->postLanguage,
        );
    }

    /**
     * The date as the draft holds it: the moment it was drawn with while the
     * field still shows that moment as drawn — never read again from a wall
     * clock an hour the clocks repeat reads two ways — and what is typed
     * otherwise.
     */
    private function draftDate(): ?CarbonImmutable
    {
        if ($this->drawnPublishAt !== null && $this->publishAt === $this->dateInput(CarbonImmutable::parse($this->drawnPublishAt))) {
            return CarbonImmutable::parse($this->drawnPublishAt);
        }

        // The moment the post was published, as the calendar offers it: that very moment, for the same reason.
        if ($this->postedAt() !== null && $this->publishAt === $this->dateInput($this->postedAt())) {
            return $this->postedAt();
        }

        return $this->parsedDate($this->publishAt);
    }

    /** When the published post these comments are for was published: the earliest they may start; none for a publication. */
    private function postedAt(): ?CarbonImmutable
    {
        return once(function (): ?CarbonImmutable {
            $plan = $this->boost ? StudioPlan::query()->find($this->planId) : null;

            return $plan === null ? null : StudioDiscussionValidationRules::boostFloor($plan);
        });
    }

    /**
     * The plan a photo is kept on: the page's own, or — on a new publication
     * — the Draft made for its first photo. None when there is none to keep
     * it on, said by refusePhoto().
     */
    abstract protected function photoPlan(): ?StudioPlan;

    /**
     * Says why the photo was not saved or removed: the plan was changed,
     * deleted or closed meanwhile, or the administrator may no longer manage
     * plans. What a refusal means for the page is the page's to show.
     */
    abstract protected function refusePhoto(CannotManageStudioPlanException $exception, string $what = 'saved'): void;

    /**
     * Stores a photo on the plan through the plan's own action, against the
     * version this editor last read or wrote, and asks for its analysis. A
     * file the site can't use is said by the field it came from. Whether the
     * photo was kept.
     */
    private function keepPhoto(string $field, UploadedFile $file, ImageInputSource $source, ?string $takenFrom = null): bool
    {
        $plan = $this->photoPlan();

        if ($plan === null) {
            return false;
        }

        $previous = $plan->image_asset_id !== null ? MediaAsset::query()->find($plan->image_asset_id)?->original_filename : null;

        try {
            app(SetStudioPlanImageAction::class)->handle($this->admin(), $plan, $file, $this->lockVersion, $source, $takenFrom);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refusePhoto($exception);

            return false;
        } catch (ImageIngestException $exception) {
            report($exception);
            $this->addError($field, $field === 'photo'
                ? 'This image can’t be used. Choose another JPEG, PNG or WebP image.'
                : 'The file at this link isn’t an image the site takes. Use a JPEG, PNG or WebP image.');

            return false;
        }

        // The action keeps the copy it was handed in step with the row it
        // wrote: only the photo and the version moved. Said once the language
        // chosen for it is saved too, as one move.
        $from = $this->lockVersion;
        $this->movedVersion($plan->lock_version, said: false);

        // A file replaced whatever a link brought, so that link may bring it back.
        if ($source === ImageInputSource::Upload) {
            $this->importedFrom = '';
        }

        $this->forgetPhotoInputs();
        $this->linkedVideoStill = null;
        $this->replacedPhoto = $previous;
        $this->keptMediaId = $plan->image_asset_id;
        $this->dispatch('rg-studio-photo-kept', saved: true);
        // Its post is written in the language chosen on the page, saved or not.
        $this->keepChosenLanguage($plan);
        $this->saidMovedFrom($from);
        $this->analysePhoto($plan);

        return true;
    }

    /**
     * Saves the language chosen on the page and not saved yet — chosen on a
     * new publication before its first media made its Draft, or refused when
     * it was chosen — before the post of media just kept is written, since
     * its request writes in the language the plan is saved with. That alone,
     * through SetStudioPlanLanguageAction, as a language chosen is saved:
     * everything else typed stays as typed and as unsaved as it was. A save
     * refused — the plan changed elsewhere — leaves the language unsaved, and
     * the post is written in the saved one.
     */
    private function keepChosenLanguage(StudioPlan $plan): void
    {
        if ($this->postLanguage === '' || $this->postLanguage === $plan->language) {
            return;
        }

        try {
            $written = app(SetStudioPlanLanguageAction::class)->handle($this->admin(), $plan, $this->postLanguage, $this->lockVersion);
        } catch (CannotManageStudioPlanException|ValidationException) {
            return;
        }

        if (! $written) {
            return;
        }

        // Said with the media's write it follows, as one move (saidMovedFrom()).
        $this->movedVersion($plan->lock_version, said: false);
        $this->savedInPart($plan);
    }

    /** A part of the post was saved alone on the plan — its language, or its texts — as it is now: what the page compares the draft with takes it. */
    abstract protected function savedInPart(StudioPlan $plan): void;

    /**
     * Asks for the photo just stored to be analysed — a new attempt for the
     * new photo, so nothing of the one before is shown for it. With analysis
     * not configured, or refused, the photo stays saved and the card says
     * what stands.
     */
    private function analysePhoto(StudioPlan $plan): void
    {
        if ($plan->image_asset_id === null) {
            return;
        }

        try {
            app(RequestStudioImageAnalysisAction::class)->handle($this->admin(), $plan, $plan->image_asset_id);
        } catch (CannotManageStudioPlanException|CannotRequestStudioImageAnalysisException) {
            // Nothing was queued; the card reads the plan as it is.
        } catch (Throwable $exception) {
            // The photo is saved either way, and the card offers the analysis again.
            report($exception);
        }
    }

    /**
     * What a link brings, read as the site's own upload form reads it; none —
     * said by the field — when importing is switched off, the site is
     * blocked, the address is not one to fetch, or there is nothing to take.
     */
    private function resolveLink(string $url): ?ResolvedMediaLink
    {
        try {
            return app(ResolveMediaLinkAction::class)->handle($this->admin(), $url);
        } catch (UrlImportDisabledException) {
            $this->addError('imageUrl', 'Importing from links is switched off in Project settings.');
        } catch (ImportDomainBlockedException) {
            $this->addError('imageUrl', self::BLOCKED_SITE);
        } catch (UnsafeImportUrlException $exception) {
            $this->addError('imageUrl', self::addressRefused($exception));
        } catch (MediaLinkRefusedException|RateLimitExceededException $exception) {
            // What the upload form tells a member, said the same way here.
            $this->addError('imageUrl', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('imageUrl', 'This post couldn’t be read. Try again, or upload the file.');
        }

        return null;
    }

    /** Why an address was not even asked: its site is not found, or it is none the site may fetch from. */
    private static function addressRefused(UnsafeImportUrlException $exception): string
    {
        return $exception->isUnresolved()
            ? 'The site of this link can’t be found. Check the address, or upload the file.'
            : 'Nothing can be taken from this address. It isn’t a public web address on the usual port. Use another link, or upload the file.';
    }

    /**
     * Gives the plan an uploaded video or GIF through the plan's own action,
     * against the version this editor last read or wrote. Its analysis is
     * asked for once it is processed, of its poster. Whether it was kept.
     */
    private function keepVideo(UploadedFile $file): bool
    {
        $plan = $this->photoPlan();

        if ($plan === null) {
            return false;
        }

        $previous = $plan->image_asset_id !== null ? MediaAsset::query()->find($plan->image_asset_id)?->original_filename : null;

        try {
            app(SetStudioPlanVideoAction::class)->fromFile($this->admin(), $plan, $file, $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refusePhoto($exception);

            return false;
        } catch (VideoIngestException $exception) {
            // The file's fault, as the upload form says it: said, never reported.
            $this->addError('photo', match (true) {
                $exception instanceof VideoTooLongException => 'This video is longer than '.self::maxVideoSeconds().' seconds.',
                $exception instanceof VideoTooLargeException => 'Choose a video of '.Number::fileSize(self::maxVideoKilobytes() * 1024).' or less.',
                default => 'This video can’t be used. Choose another MP4, MOV or WebM video, or a GIF.',
            });

            return false;
        } catch (Throwable $exception) {
            // The host's — ffprobe missing or stalled, storage failing — not
            // the file's: reported, and said by the drop zone, as the upload
            // form says it, so the editor is never left waiting.
            report($exception);
            $this->addError('photo', 'The video couldn’t be checked just now. Try again.');

            return false;
        } finally {
            // Its original is stored by now, or nothing was: the temporary
            // upload, up to the video limit, need not wait a day for clean-up.
            if ($file instanceof TemporaryUploadedFile) {
                $file->delete();
            }
        }

        $this->keptMedia($plan, $previous, fromUpload: true);

        return true;
    }

    /**
     * Gives the plan the video a link brings: fetched and processed by the
     * media queue, its page's still shown meanwhile. Whether it was kept.
     */
    private function keepLinkedVideo(string $videoUrl, string $link, ?string $still): bool
    {
        $plan = $this->photoPlan();

        if ($plan === null) {
            return false;
        }

        $previous = $plan->image_asset_id !== null ? MediaAsset::query()->find($plan->image_asset_id)?->original_filename : null;

        try {
            app(SetStudioPlanVideoAction::class)->fromLink($this->admin(), $plan, $videoUrl, $link, $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refusePhoto($exception);

            return false;
        }

        $this->keptMedia($plan, $previous, fromUpload: false);
        $this->linkedVideoStill = $still !== null && str_starts_with($still, 'https://') ? $still : null;

        return true;
    }

    /** What keeping a video leaves the editor with, as keeping a photo does — less its analysis, which waits for the poster. */
    private function keptMedia(StudioPlan $plan, ?string $previous, bool $fromUpload): void
    {
        $from = $this->lockVersion;
        $this->movedVersion($plan->lock_version, said: false);

        if ($fromUpload) {
            $this->importedFrom = '';
        }

        $this->forgetPhotoInputs();
        $this->linkedVideoStill = null;
        $this->replacedPhoto = $previous;
        $this->keptMediaId = $plan->image_asset_id;
        $this->dispatch('rg-studio-photo-kept', saved: true);
        // Its poster's post is written once processed, in the language the plan is saved with by then.
        $this->keepChosenLanguage($plan);
        $this->saidMovedFrom($from);
    }

    /** Whether an upload is a video or an animated GIF, by what its contents say it is — the upload form's own rule. */
    private static function isVideoFile(mixed $file): bool
    {
        return $file instanceof UploadedFile && in_array($file->getMimeType(), (array) config('uploads.videos.mimetypes'), true);
    }

    private function forgetPhotoInputs(): void
    {
        $this->photo = null;
        $this->imageUrl = '';
        $this->resetErrorBag(['photo', 'imageUrl']);
    }

    /**
     * Another editor on this page — the discussion's
     * (StudioPlanDiscussionEditor), the post votes'
     * (StudioPlanPostVotesEditor) or the comment votes'
     * (StudioPlanDiscussionVotesEditor) — moved the plan's version with a save
     * of its own: taken, when it was written
     * from the version this editor holds, the plan is at the version it says
     * now, and the post's texts and settings are still the ones this editor
     * drew (holdsSaved()) — what the browser says is never enough. The
     * post's fields are never read again: they may hold what is typed and
     * unsaved. Any other move is somebody else's, said by
     * versionMovedElsewhere().
     */
    #[On(StudioPlanDiscussionEditor::VERSION_EVENT)]
    #[Renderless]
    public function followVersion(mixed $planId, mixed $previous, mixed $current, mixed $source = null): void
    {
        if (! in_array($source, self::OTHER_EDITORS, true) || ! is_numeric($planId) || (int) $planId !== $this->planId || $this->planId === 0
            || ! is_numeric($previous) || ! is_numeric($current) || (int) $current === $this->lockVersion) {
            return;
        }

        if ((int) $previous === $this->lockVersion && (int) $current === $this->lockVersion + 1 && $this->holdsSavedAt((int) $current)) {
            $this->lockVersion = (int) $current;
            $this->drawnAgainIf($this->versionTaken());

            return;
        }

        $this->versionMovedElsewhere();
        $this->forceRender();
    }

    /**
     * Another editor on this page — the discussion's, the post votes' or the
     * comment votes' — drew the plan again — its Reload — at the version it says: taken here too when the plan is at it with
     * the post as this editor drew it, what is typed staying as typed.
     * Otherwise the post changed as well, and this editor asks for its own
     * Reload.
     */
    #[On(StudioPlanDiscussionEditor::RELOAD_EVENT)]
    #[Renderless]
    public function followReload(mixed $planId, mixed $current, mixed $source = null): void
    {
        if (! in_array($source, self::OTHER_EDITORS, true) || ! is_numeric($planId) || (int) $planId !== $this->planId || $this->planId === 0
            || ! is_numeric($current) || (int) $current === $this->lockVersion) {
            return;
        }

        if ($this->holdsSavedAt((int) $current)) {
            $this->lockVersion = (int) $current;
            $this->drawnAgainIf($this->versionTaken());

            return;
        }

        $this->versionMovedElsewhere();
        $this->forceRender();
    }

    /** The plan moved to a version neither editor on this page wrote. */
    protected function versionMovedElsewhere(): void {}

    /**
     * The plan moved to a version taken here: the other editor's, with the
     * post as this one drew it. Whether that changes what the page says.
     */
    protected function versionTaken(): bool
    {
        return false;
    }

    /**
     * Another editor's write, taken, is drawn again only where the page shows
     * it — the Publication step's plan as saved, or a notice it takes back:
     * the other editors draw their own, and the post as typed is unchanged.
     * The listeners are renderless (#[Renderless]), which Livewire honours only
     * when a request carries nothing else for the page: a step clicked on the
     * same request is drawn as ever.
     */
    private function drawnAgainIf(bool $changed): void
    {
        if ($changed || $this->step === 'publication') {
            $this->forceRender();
        }
    }

    /** A field set on a request that also carries another editor's write is drawn too. */
    public function updated(): void
    {
        $this->forceRender();
    }

    /** Whether the plan's texts and settings are still the ones this editor last drew or saved. */
    abstract protected function holdsSaved(StudioPlan $plan): bool;

    /** Says to the other editors on the page that this one drew the plan again, at the version it holds now. */
    protected function saidReloaded(): void
    {
        if ($this->planId !== 0) {
            $this->dispatch(StudioPlanDiscussionEditor::RELOAD_EVENT, planId: $this->planId, current: $this->lockVersion, source: 'editor');
        }
    }

    /**
     * Whether the plan is at this version now — or past it, a later write
     * already made by the time this move is heard of, said on its own or
     * found as a conflict when this editor writes — its post as this editor
     * holds it saved.
     */
    private function holdsSavedAt(int $version): bool
    {
        $plan = StudioPlan::query()->find($this->planId);

        return $plan !== null && $plan->lock_version >= $version && $this->holdsSaved($plan);
    }

    /**
     * Takes the version a write of this editor's left, and says so to the
     * other editors on the page, so none takes another's write for somebody
     * else's.
     */
    protected function movedVersion(int $current, bool $said = true): void
    {
        $previous = $this->lockVersion;
        $this->lockVersion = $current;

        if ($said && $this->planId !== 0 && $current !== $previous) {
            $this->dispatch(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $this->planId, previous: $previous, current: $current, source: 'editor');
        }
    }

    /**
     * Says the writes this editor made one after the other in one request —
     * media kept, then the language chosen for it — as one move from the
     * version before the first (StudioPlanDiscussionEditor::isOneMove()): the
     * other editors take it as they take one write, and never see a version
     * the plan has already left.
     */
    private function saidMovedFrom(int $previous): void
    {
        if ($this->planId !== 0 && $this->lockVersion !== $previous) {
            $this->dispatch(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $this->planId, previous: $previous, current: $this->lockVersion, source: 'editor', writes: $this->lockVersion - $previous);
        }
    }

    /**
     * What the editor shows besides the draft: the steps, the plan's photo
     * and where a new one comes from, the Personas, categories, tags and
     * rating groups to choose from, the limits, and the publication card as
     * the draft stands.
     *
     * @return array<string, mixed>
     */
    protected function editorViewData(?StudioPlan $plan): array
    {
        $author = $this->authorUserId !== '' ? User::query()->with('avatarAsset.variants')->find((int) $this->authorUserId) : null;
        $category = $this->categoryId !== '' ? Category::query()->find((int) $this->categoryId) : null;
        $photo = $this->photoDetails($plan?->imageAsset);
        $mode = StudioPlanPublicationMode::tryFrom($this->publicationMode) ?? StudioPlanPublicationMode::Now;
        $linkHost = strtolower((string) parse_url(trim($this->imageUrl), PHP_URL_HOST));
        $detectedPlatform = $linkHost === '' ? null : array_key_first(array_filter(self::PLATFORMS, fn (array $hosts): bool => collect($hosts)->contains(fn (string $host): bool => $linkHost === $host || str_ends_with($linkHost, '.'.$host))));

        return [
            'steps' => collect($this->steps())->map(fn (array $step, string $key): array => ['key' => $key, 'label' => $step[0], 'caption' => $step[1]])->values()->all(),
            'stepNumber' => array_search($this->step, array_keys($this->steps()), true) + 1,
            'stepCount' => count($this->steps()),
            'stepLabel' => ($this->step === 'post' ? 'Post · '.($this->postTab === 'votes' ? 'Votes' : ($this->boost ? 'Post' : 'Media & texts')) : $this->steps()[$this->step][0] ?? ''),
            'shownPhoto' => $photo,
            // The card is about the plan the photo is kept on, and drawn afresh for each photo.
            'analysisPlanId' => $this->planId,
            'analysisImageId' => $plan?->image_asset_id,
            // Media kept on this page goes on to its thread once its post is written.
            'afterMedia' => $plan?->image_asset_id !== null && $plan->image_asset_id === $this->keptMediaId,
            'replacedPhoto' => $this->replacedPhoto,
            'analysisConfigured' => app(StudioPostWriter::class)->isConfigured(),
            'languages' => $this->languageOptions(),
            // The post's language as its combobox names it, for the hint saying who is drawn by it.
            'postLanguageName' => app(LocaleManager::class)->label($this->postLanguage),
            // The thread taken in, for Write the thread again (StudioPlanThreadQuery).
            'thread' => app(StudioPlanThreadQuery::class)->takenIn($plan),
            // The final texts the administrator gave in a language the post no longer has, said under their fields while they hold them.
            'ownTextsShown' => array_map(fn (array $kept): array => [...$kept, 'languageName' => app(LocaleManager::class)->label($kept['language'])], array_filter(
                $this->ownTexts,
                fn (array $kept): bool => $kept['language'] !== $this->postLanguage,
            )),
            'detectedPlatform' => $detectedPlatform,
            'maxImageSize' => Number::fileSize(self::maxImageKilobytes() * 1024),
            'maxVideoSize' => Number::fileSize(self::maxVideoKilobytes() * 1024),
            'maxVideoSeconds' => self::maxVideoSeconds(),
            'author' => StudioPlanFormat::author($author),
            'authorChoices' => $this->authorChoices(),
            'categories' => $this->categoryOptions($category),
            'tags' => $this->tagChoices(),
            'ratingGroups' => $this->ratingGroups(),
            'limits' => [
                'title' => PostContentRules::TITLE_LIMIT,
                'titleMin' => PostContentRules::TITLE_MIN_LENGTH,
                'description' => PostContentRules::DESCRIPTION_LIMIT,
                'sourceUrl' => PostContentRules::SOURCE_URL_LIMIT,
                'tags' => PostContentRules::MOST_TAGS,
                // Comments for a published post start no earlier than it, as the save holds them to.
                'earliest' => $this->dateInput($this->postedAt() ?? CarbonImmutable::parse(StudioPlanValidationRules::EARLIEST_PUBLISH_AT)),
                'posted' => $this->postedAt() !== null ? $this->dateInput($this->postedAt()) : null,
                'latest' => $this->dateInput(CarbonImmutable::parse(StudioPlanValidationRules::LATEST_PUBLISH_AT)->startOfMinute()),
            ],
            'modes' => $this->boost ? [
                StudioPlanPublicationMode::Now->value => ['label' => 'Start when approved', 'help' => 'The comments start once the plan is approved and runs. Saving the draft publishes nothing.'],
                StudioPlanPublicationMode::AtDate->value => ['label' => 'Start at a chosen moment', 'help' => 'Past or future, no earlier than the post: a past moment is written as a past date, a future one waits for it.'],
            ] : [
                StudioPlanPublicationMode::Now->value => ['label' => 'Publish now', 'help' => 'Published when the plan is approved and runs. Saving the draft publishes nothing.'],
                StudioPlanPublicationMode::AtDate->value => ['label' => 'On a chosen date', 'help' => 'A future or past date the post will carry as its own.'],
            ],
            'timezone' => $this->zone(),
            'publication' => $this->publicationViewData($plan),
            'card' => [
                'image' => $photo['url'] ?? null,
                'title' => trim($this->postTitle),
                'description' => trim($this->postDescription),
                'author' => StudioPlanFormat::author($author),
                'category' => $category?->translatedName(),
                // In the form's own zone, as its field shows it.
                'when' => StudioPlanFormat::publication($mode, $mode === StudioPlanPublicationMode::AtDate ? $this->draftDate() : null, $this->zone()),
            ],
        ];
    }

    protected function admin(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    protected function toast(string $message, string $tone = 'success'): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: $tone);
    }

    /**
     * The time zone the draft's date is shown and read in: the one the form
     * was drawn with — another tab taking another zone never moves a date
     * here — until this page takes one (useZone()).
     */
    protected function zone(): string
    {
        return $this->timeZone !== '' ? $this->timeZone : AdminTimeZone::current();
    }

    /** The date field's value for a date, in the form's time zone; seconds only when it has them. */
    protected function dateInput(?CarbonImmutable $at): string
    {
        if ($at === null) {
            return '';
        }

        $at = $at->setTimezone($this->zone());

        return $at->format($at->second === 0 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s');
    }

    /**
     * The date field's value as a date in the form's time zone; none for an
     * empty or malformed one. A moment a change of the clocks skips is taken
     * as the one after it.
     */
    protected function parsedDate(string $value): ?CarbonImmutable
    {
        foreach (['Y-m-d\TH:i:s', 'Y-m-d\TH:i'] as $format) {
            try {
                // Read as a wall clock first, where no moment is skipped: a value that is no date — the 30th of February — is refused.
                $wall = CarbonImmutable::createFromFormat('!'.$format, $value, 'UTC');
            } catch (InvalidFormatException) {
                continue;
            }

            if ($wall !== null && $wall->format($format) === $value) {
                return CarbonImmutable::createFromFormat('!'.$format, $value, $this->zone()) ?: null;
            }
        }

        return null;
    }

    /**
     * How many of the draft's values differ from what is saved, compared as
     * the browser compares them (resources/js/admin/editor.js): each as text,
     * each list of ids in ascending order.
     */
    protected function unsavedValues(): int
    {
        $ids = function (array $ids): string {
            $ids = array_map(intval(...), array_values($ids));
            sort($ids);

            return implode(',', $ids);
        };

        $draft = [
            'title' => $this->postTitle,
            'description' => $this->postDescription,
            'language' => $this->postLanguage,
            'sourceUrl' => $this->sourceUrl,
            'authorUserId' => $this->authorUserId,
            'categoryId' => $this->categoryId,
            'tagIds' => $ids($this->tagIds),
            'authorAnswers' => $ids(array_filter($this->authorAnswers, fn (mixed $option): bool => $option !== '' && $option !== null)),
            'publicationMode' => $this->publicationMode,
            'publishAt' => $this->publicationMode === StudioPlanPublicationMode::AtDate->value ? $this->publishAt : '',
        ];

        $changed = count(array_filter($this->saved, fn (string $value, string $key): bool => (string) ($draft[$key] ?? '') !== $value, ARRAY_FILTER_USE_BOTH));

        // The same wall clock in an hour the clocks repeat may stand for another moment than the one saved.
        if ($this->planId !== 0 && $this->publicationMode === StudioPlanPublicationMode::AtDate->value
            && $draft['publishAt'] === ($this->saved['publishAt'] ?? null) && $this->drawnPublishAt !== null) {
            $saved = StudioPlan::query()->whereKey($this->planId)->value('publish_at');

            if ($saved !== null && ! CarbonImmutable::parse($this->drawnPublishAt)->equalTo(CarbonImmutable::parse((string) $saved, 'UTC'))) {
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * What the Publication step shows of the saved plan: what approving it
     * now would write and how it would run (StudioActionPlan::summary()),
     * every reason the approval preflight finds it is not ready — each with
     * the step that holds it — and whether the executor runs. Worked out only
     * while the step is on screen.
     *
     * @return array{summary: ?array<string, mixed>, problems: list<array{code: string, message: string, part: string, where: string}>, warnings: list<array{code: string, message: string}>, approvable: bool, executorOn: bool}
     */
    protected function publicationViewData(?StudioPlan $plan): array
    {
        if ($this->step !== 'publication' || $plan === null) {
            return ['summary' => null, 'problems' => [], 'warnings' => [], 'approvable' => false, 'executorOn' => false];
        }

        $preflight = app(StudioPlanApprovalPreflight::class);
        $problems = $plan->isDraft() ? $preflight->problems($plan) : [];
        // A boost's post votes are on its Post step's Votes tab, its comments' on its Discussion step: read only when a vote has a problem.
        $votesPart = $plan->isBoost() && array_filter($problems, fn (StudioPlanApprovalProblem $problem): bool => $problem->field() === 'votes') !== []
            ? $this->boostVotesPart($plan)
            : ['part' => 'votes', 'where' => 'Post · Votes'];

        return [
            'summary' => app(StudioActionPlan::class)->summary($plan),
            'problems' => array_map(fn (StudioPlanApprovalProblem $problem): array => [
                'code' => $problem->value,
                'message' => $problem->message(),
                ...match ($problem->field()) {
                    'photo' => ['part' => 'image', 'where' => 'Post · Media'],
                    'publishAt', 'target' => ['part' => 'publication', 'where' => 'Publication'],
                    'discussion' => ['part' => 'discussion', 'where' => 'Discussion'],
                    'votes' => $votesPart,
                    default => ['part' => 'texts', 'where' => 'Post'],
                },
            ], $problems),
            // Never in the way of the approval: what to know before giving it.
            'warnings' => $plan->isDraft() ? array_map(fn (StudioPlanApprovalWarning $warning): array => ['code' => $warning->value, 'message' => $warning->message()], $preflight->warnings($plan)) : [],
            'approvable' => $plan->isDraft() && $problems === [],
            'executorOn' => app(StudioExecutionSwitch::class)->isOn(),
        ];
    }

    /**
     * Where a boost's vote problems are fixed: on its Discussion step when
     * every vote they mark is on a comment, else on its Post step's Votes
     * tab — the votes on the post and the answers to its questions, and a
     * problem marked on no vote, too many votes in all.
     *
     * @return array{part: string, where: string}
     */
    private function boostVotesPart(StudioPlan $plan): array
    {
        $marked = array_keys(app(StudioVoteValidationRules::class)->readinessByVote($plan));
        $onComments = $marked !== [] && ! StudioPlanVote::query()->whereKey($marked)->where('type', '!=', StudioActionType::VoteComment)->exists();

        return $onComments ? ['part' => 'discussion', 'where' => 'Discussion'] : ['part' => 'votes', 'where' => 'Post · Votes'];
    }

    /** The step that holds a field, by its key in the error bag — a boost's language is over every step it has. */
    private function stepOf(string $field): ?string
    {
        return match (true) {
            in_array($field, ['publicationMode', 'publishAt'], true) => 'publication',
            $field === '', $this->boost => null,
            default => 'post',
        };
    }

    private function stepAt(int $offset): string
    {
        $keys = array_keys($this->steps());
        $at = array_search($this->step, $keys, true);

        return $keys[max(0, min(count($keys) - 1, ($at === false ? 0 : $at) + $offset))];
    }

    /** @return list<int> */
    private function chosenTagIds(): array
    {
        return array_values(array_unique(array_map(intval(...), array_filter($this->tagIds, is_numeric(...)))));
    }

    private static function maxImageKilobytes(): int
    {
        return (int) config('uploads.images.max_kilobytes', 5120);
    }

    private static function maxVideoKilobytes(): int
    {
        return (int) config('uploads.videos.max_upload_kilobytes');
    }

    private static function maxVideoSeconds(): int
    {
        return (int) config('uploads.videos.max_duration_seconds');
    }

    /**
     * A photo is held to the image rules; a video or GIF — by what its
     * contents say it is — to the video rules the upload form holds one to,
     * and to ffprobe and the upload policy once it is stored.
     *
     * @return array<string, list<mixed>>
     */
    private function imageRules(): array
    {
        return [
            'photo' => self::isVideoFile($this->photo)
                ? ['nullable', 'file', 'mimetypes:'.implode(',', (array) config('uploads.videos.mimetypes')), 'max:'.self::maxVideoKilobytes()]
                : ['nullable', File::image()->types(['jpg', 'jpeg', 'png', 'webp'])->max(self::maxImageKilobytes())],
            'imageUrl' => ['nullable', 'url:http,https', 'max:'.PostContentRules::SOURCE_URL_LIMIT],
        ];
    }

    /** @return array<string, string> */
    private function imageMessages(): array
    {
        $kind = 'Choose a JPEG, PNG or WebP image, an MP4, MOV or WebM video, or a GIF.';

        return [
            'photo.image' => $kind,
            'photo.mimes' => $kind,
            'photo.mimetypes' => $kind,
            'photo.max' => self::isVideoFile($this->photo)
                ? 'Choose a video of '.Number::fileSize(self::maxVideoKilobytes() * 1024).' or less.'
                : 'Choose an image of '.Number::fileSize(self::maxImageKilobytes() * 1024).' or less.',
            'photo.file' => $kind,
            'imageUrl.*' => 'Paste the full link of an image, a video or a post, starting with https:// or http://.',
        ];
    }

    /**
     * The plan's photo or video as the editor shows it, with what it is — its
     * size, type and length — its rating, for the moderator's buttons (the
     * line saying it is StudioPlanMediaRating's), and how far a video has
     * got: on its way (its link's still meanwhile, when a link brought it),
     * ready to play with its poster, or failed. None while the plan has none.
     *
     * @return array{url: ?string, name: ?string, details: list<string>, rating: string, ratedByModerator: bool, kind: string, status: string, video: array{src: string, poster: ?string}|null, still: ?string}|null
     */
    private function photoDetails(?MediaAsset $saved): ?array
    {
        if ($saved === null) {
            return null;
        }

        $saved->loadMissing('variants');
        $presenter = app(PostImagePresenter::class);
        $kind = match ($saved->media_type) {
            MediaType::Video => 'video',
            MediaType::Animation => 'animation',
            default => 'photo',
        };
        $status = match ($saved->status) {
            MediaStatus::Ready => 'ready',
            MediaStatus::Failed => 'failed',
            default => 'processing',
        };
        $video = $kind !== 'photo' && $status === 'ready' ? $presenter->assetVideo($saved, PostImageContext::Standalone) : null;

        return [
            // A video's picture is its poster, which only processing makes.
            'url' => $kind === 'photo' || $status === 'ready' ? $presenter->assetPreviewUrl($saved) : null,
            'name' => $saved->original_filename,
            'details' => array_values(array_filter([
                $saved->width !== null && $saved->height !== null ? $saved->width.' × '.$saved->height : null,
                $saved->duration_ms !== null ? ((int) round($saved->duration_ms / 1000)).' s' : null,
                (int) $saved->byte_size > 0 ? Number::fileSize((int) $saved->byte_size, precision: 1) : null,
                $saved->mime_type !== 'application/octet-stream' ? $saved->mime_type : null,
            ])),
            'rating' => $saved->content_rating->value,
            'ratedByModerator' => $saved->content_rating_source === ContentRatingSource::Moderator,
            'kind' => $kind,
            'status' => $status,
            'video' => $video !== null ? ['src' => $video->src, 'poster' => $video->poster] : null,
            'still' => $status === 'processing' ? $this->linkedVideoStill : null,
        ];
    }

    /**
     * The Personas offered as the author: those matching the search, at most
     * a handful, never the one already chosen — in the post language's tiers
     * (PersonasQuery::choices()): those whose own language it is, then those
     * that write it besides, each with the languages it writes, so the post's
     * own people are offered before anyone else, who may still be chosen.
     *
     * @return list<array<string, mixed>>
     */
    private function authorChoices(): array
    {
        return array_values(app(PersonasQuery::class)
            ->choices(mb_substr(trim($this->authorSearch), 0, 100), self::CHOICES + 1, $this->postLanguage)
            ->reject(fn (User $persona): bool => (string) $persona->id === $this->authorUserId)
            ->take(self::CHOICES)
            ->map(function (User $persona): ?array {
                $shown = StudioPlanFormat::author($persona);

                return $shown !== null ? [...$shown, 'languages' => $persona->personaProfile?->languageCodes() ?? []] : null;
            })
            ->filter()
            ->all());
    }

    /**
     * The categories offered: the active ones, and the chosen one even when
     * it is no longer active, so nothing is swapped for it unseen.
     *
     * @return list<array{value: string, label: string}>
     */
    private function categoryOptions(?Category $chosen): array
    {
        $options = app(ActiveCategoriesQuery::class)->get()
            ->map(fn (Category $category): array => ['value' => (string) $category->id, 'label' => $category->translatedName()]);

        if ($chosen !== null && ! $chosen->is_active) {
            $options->prepend(['value' => (string) $chosen->id, 'label' => $chosen->translatedName().' · inactive']);
        }

        return [['value' => '', 'label' => 'No category'], ...$options->values()->all()];
    }

    /**
     * The languages a post is offered in: those the site offers its
     * visitors, the project's default first — and the plan's own, as drawn,
     * as saved and as chosen now, when the site no longer offers it, kept and
     * marked, so nothing is swapped for it unseen and it can be chosen back,
     * a language chosen being saved at once.
     *
     * @return list<array{value: string, label: string, leading: string, meta?: string}>
     */
    private function languageOptions(): array
    {
        $locales = app(LocaleManager::class);
        $offered = $locales->enabled();
        $default = $locales->default();
        $codes = array_values(array_unique([$default, ...array_keys($offered)]));

        // The plan's own as drawn and as saved, and the one chosen now: each can be chosen again, whatever the site offers.
        foreach ([$this->drawnLanguage, $this->saved['language'] ?? '', $this->postLanguage] as $own) {
            if ($own !== '' && ! in_array($own, $codes, true) && $locales->isSupported($own)) {
                $codes[] = $own;
            }
        }

        return array_map(fn (string $code): array => [
            'value' => $code,
            'label' => $locales->label($code),
            'leading' => $locales->flag($code),
            ...(! array_key_exists($code, $offered) ? ['meta' => 'not offered to visitors'] : []),
            'search' => $locales->label($code).' '.$locales->nativeLabel($code).' '.$code,
        ], $codes);
    }

    /**
     * The tags chosen, and those offered to add: the ones matching the
     * search, at most a few at a time.
     *
     * @return array{chosen: list<array{id: int, name: string}>, offered: list<array{id: int, name: string}>, full: bool}
     */
    private function tagChoices(): array
    {
        $chosenIds = $this->chosenTagIds();
        $search = mb_strtolower(trim($this->tagSearch));
        /** @var Collection<int, Tag> $tags */
        $tags = Tag::query()->orderBy('name')->get(['id', 'name']);

        return [
            'chosen' => array_values($tags->filter(fn (Tag $tag): bool => in_array($tag->id, $chosenIds, true))
                ->map(fn (Tag $tag): array => ['id' => (int) $tag->id, 'name' => (string) $tag->name])->all()),
            'offered' => array_values($tags->reject(fn (Tag $tag): bool => in_array($tag->id, $chosenIds, true))
                ->filter(fn (Tag $tag): bool => $search === '' || str_contains(mb_strtolower((string) $tag->name), $search))
                ->take(self::CHOICES * 2)
                ->map(fn (Tag $tag): array => ['id' => (int) $tag->id, 'name' => (string) $tag->name])->all()),
            'full' => count($chosenIds) >= PostContentRules::MOST_TAGS,
        ];
    }

    /**
     * The rating groups the author answers in: every active one with its
     * active options, and any group or option an answer was saved for since
     * made inactive, so the answer stays visible and can be taken off.
     *
     * @return list<array{id: int, label: string, inactive: bool, options: list<array{value: string, label: string}>}>
     */
    private function ratingGroups(): array
    {
        $answered = array_map(intval(...), array_filter($this->authorAnswers, fn (mixed $option): bool => is_numeric($option)));
        $groups = app(RatingConfigurationManager::class)->activeGroups()->keyBy('id');
        $saved = RatingOption::query()->whereKey($answered)->with('group')->get();

        foreach ($saved as $option) {
            if (! $groups->has($option->rating_group_id) && $option->group !== null) {
                $groups->put($option->rating_group_id, $option->group->setRelation('options', new EloquentCollection));
            }
        }

        return array_values($groups->map(function (RatingGroup $group) use ($saved): array {
            $options = $group->options->map(fn (RatingOption $option): array => ['value' => (string) $option->id, 'label' => $option->translatedLabel()]);

            foreach ($saved->where('rating_group_id', $group->id) as $option) {
                if (! $options->contains('value', (string) $option->id)) {
                    $options->push(['value' => (string) $option->id, 'label' => $option->translatedLabel().' · inactive']);
                }
            }

            return [
                'id' => (int) $group->id,
                'label' => $group->translatedLabel(),
                'inactive' => ! $group->is_active,
                'options' => [['value' => '', 'label' => 'No answer'], ...$options->values()->all()],
            ];
        })->all());
    }
}
