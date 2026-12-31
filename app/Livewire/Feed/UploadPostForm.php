<?php

namespace App\Livewire\Feed;

use App\Actions\Analytics\RecordUserActivityAction;
use App\Actions\Import\ResolvedMediaLink;
use App\Actions\Import\ResolveMediaLinkAction;
use App\Actions\Import\StoreImportedImageAction;
use App\Actions\Posts\CreatePostAction;
use App\Data\Posts\CreatePostData;
use App\Enums\ImageInputSource;
use App\Enums\PostStatus;
use App\Enums\UserActivity;
use App\Exceptions\Abuse\RateLimitExceededException;
use App\Exceptions\Import\ImportDomainBlockedException;
use App\Exceptions\Import\ImportFetchException;
use App\Exceptions\Import\MediaLinkRefusedException;
use App\Exceptions\Import\UnsafeImportUrlException;
use App\Exceptions\Import\UrlImportDisabledException;
use App\Exceptions\Posts\CannotCreatePostException;
use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\Tag;
use App\Models\User;
use App\Queries\Categories\ActiveCategoriesQuery;
use App\Services\Media\Exceptions\ErasedImageException;
use App\Services\Media\Exceptions\ErasedVideoException;
use App\Services\Media\Exceptions\ImageIngestException;
use App\Services\Media\Exceptions\VideoIngestException;
use App\Services\Media\Exceptions\VideoTooLargeException;
use App\Services\Media\Exceptions\VideoTooLongException;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Locale\LocalNumber;
use App\Support\Media\UploadRefusals;
use App\Support\Posts\PostContentRules;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\ViewerRatingScales;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Dimensions;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\RequiredIf;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

final class UploadPostForm extends Component
{
    use WithFileUploads;

    public string $title = '';

    public ?string $description = null;

    public ?string $sourceUrl = null;

    /** @var list<int> the chosen tags, as toggleTag() keeps them */
    public array $tagIds = [];

    // Standalone category id, kept as a string because it is bound to a native
    // <select> ('' = not selected).
    public string $categoryId = '';

    // "From the author" section: toggle + one optional answer per active rating
    // group, keyed by group id ('' = not selected).
    public bool $knowsCorrectAnswer = false;

    /** @var array<int|string, string|null> */
    public array $authorAnswers = [];

    /** @var UploadedFile|null an upload, or the picture a link brought (StoreImportedImageAction) */
    public $image = null;

    /**
     * A video or animated GIF in place of a picture: the dropzone sends a file
     * here or to $image by its type, never to both.
     *
     * @var TemporaryUploadedFile|null
     */
    public $video = null;

    /** Whether the link being posted brought a video, so no picture is asked for. */
    private bool $linksToVideo = false;

    public ?string $importedImageUrl = null;

    /**
     * What the link field shows before posting, once the link is read: its
     * still, and whether it is a video and how long. Shown, never trusted.
     *
     * @var array{video: bool, image: ?string, duration: ?string}|null
     */
    public ?array $linkPreview = null;

    /** The link last read for its preview: posting that same link takes what it came to, never reading it twice. */
    #[Locked]
    public string $previewedLink = '';

    /** @var array<string, mixed>|null what $previewedLink came to (ResolvedMediaLink::toArray) */
    #[Locked]
    public ?array $previewedResolution = null;

    /**
     * Our own copy of the picture $previewedLink brings — or of its video's
     * still — fetched as it was read, among Livewire's temporary uploads:
     * shown as its preview, never the site's own address, which it may refuse
     * another page. A picture's is posted as it is, never fetched twice. Its
     * file name there; empty for none.
     */
    #[Locked]
    public string $linkedPicture = '';

    public string $activeTab = 'upload';

    public ?string $submitError = null;

    /** @var list<array{id: int, name: string, posts_count: int}> every tag, with how many posts it has (loadTags()) */
    public array $tags = [];

    public string $tagSearch = '';

    /**
     * Whether the form is drawn. The header's copy, in every member's page,
     * starts shut (`:opened="false"`): until it is first opened
     * (upload-modal-opened) it draws only a placeholder and asks the database
     * nothing — not its categories, not every tag with its count of posts
     * (docs/architecture/performance.md, "The upload form and the bell on
     * demand").
     */
    public bool $opened = true;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
        $this->refuseWhileUploadsArePaused();

        if ($this->opened) {
            $this->loadTags();
        }
    }

    #[On('upload-modal-opened')]
    public function resetUploadForm(): void
    {
        $this->opened = true;
        $this->reset(['title', 'description', 'sourceUrl', 'image', 'video', 'importedImageUrl', 'tagIds', 'tagSearch', 'submitError', 'categoryId', 'knowsCorrectAnswer', 'authorAnswers', 'linkPreview', 'previewedLink', 'previewedResolution', 'linkedPicture']);
        $this->loadTags();
        $this->activeTab = 'upload';
        $this->resetValidation();
    }

    /**
     * The cross over a preview: whatever was chosen — a file or a link — goes,
     * with what was said of it, and the choice of a file or a link is back.
     */
    public function forgetMedia(): void
    {
        $this->forgetLinkedPicture();
        $this->reset(['image', 'video', 'importedImageUrl', 'linkPreview', 'previewedLink', 'previewedResolution', 'submitError']);
        $this->resetErrorBag(['image', 'video', 'importedImageUrl']);
    }

    /**
     * A new file chosen: what was said of the one before — a failed upload,
     * a refused file — goes with it. The new file is said of again once it is
     * uploaded and checked.
     */
    public function forgetMediaErrors(): void
    {
        $this->resetErrorBag(['image', 'video']);
    }

    /**
     * Reads a link as it is pasted — through the same Action posting uses,
     * its rate limit and its rules — and shows what it would post: its
     * picture, or its video's still and length; or why not, at once rather
     * than after Publish. Nothing is fetched for an account that may not post.
     */
    public function previewLink(mixed $url = null): void
    {
        abort_unless(auth()->check(), 403);

        $url = is_string($url) ? trim($url) : '';
        $this->importedImageUrl = $url !== '' ? $url : null;
        $this->resetErrorBag('importedImageUrl');
        $this->linkPreview = null;

        if ($url === '') {
            $this->previewedLink = '';
            $this->previewedResolution = null;
            $this->forgetLinkedPicture();

            return;
        }

        if ($url === $this->previewedLink && $this->previewedResolution !== null) {
            $resolved = ResolvedMediaLink::fromArray($this->previewedResolution);
            $picture = $this->linkedPictureFile();

            // A picture with no copy left to show, its temporary file gone, is read again.
            if ($resolved->imageUrl === null || $picture?->isPreviewable()) {
                $this->linkPreview = self::previewOf($resolved, $picture);

                return;
            }
        }

        $this->forgetLinkedPicture();

        $author = auth()->user();

        if (! $author instanceof User || ! $author->can('create', Post::class) || $author->needsAddressConfirmation()
            || ! app(ProjectSettingsManager::class)->featureEnabled('allow_user_uploads')) {
            return;
        }

        $this->validateOnly('importedImageUrl');

        try {
            $resolved = app(ResolveMediaLinkAction::class)->handle($author, $url);
            // The picture it brings is fetched now, as posting would fetch it,
            // and held to the picture's own rules: what will not come — the
            // site refusing this server, no picture there, one too large — is
            // said at once, and the preview is the copy that would be posted.
            $picture = $resolved->imageUrl !== null ? $this->copyOfLinkedPicture($resolved->imageUrl) : null;
        } catch (\Throwable $exception) {
            $this->addError('importedImageUrl', self::linkError($exception));

            return;
        }

        if ($picture !== null && ($refusal = $this->pictureRefusal($picture)) !== null) {
            $this->addError('importedImageUrl', $refusal);
            $picture->delete();

            return;
        }

        // A video's still, fetched the same way as best it can be: shown as our
        // own copy, which no site's guard against other pages can refuse — X's
        // and RedGifs' refuse a page of another site. One that will not come
        // leaves the site's own address, as before.
        if ($picture === null && $resolved->isVideo() && ! $resolved->isGifFile() && $resolved->previewImageUrl !== null) {
            try {
                $picture = $this->copyOfLinkedPicture($resolved->previewImageUrl);
            } catch (\Throwable) {
                $picture = null;
            }
        }

        $this->linkedPicture = $picture?->getFilename() ?? '';

        $this->previewedLink = $url;
        $this->previewedResolution = $resolved->toArray();
        $this->linkPreview = self::previewOf($resolved, $picture);
    }

    public function submit(): void
    {
        abort_unless(auth()->check(), 403);
        // Checked again here: a page drawn before uploads were paused still
        // has this form, and pausing them must stop every new post.
        $this->refuseWhileUploadsArePaused();

        $createPostAction = app(CreatePostAction::class);

        $this->submitError = null;
        $imageSource = ImageInputSource::Upload;

        // Said before anything is fetched or stored: an account that has not
        // confirmed its address may not post, and is told how to.
        if (auth()->user()?->needsAddressConfirmation()) {
            $this->submitError = __('ui.account_confirmation.required');

            return;
        }

        // Captured separately from $this->image: a successful submission
        // below resets $this->image to null, but this local reference must
        // still point at the temp file so the finally block can clean it up
        // either way.
        $importedTempFile = null;
        // The copy the link's preview fetched, when posting takes it: let go of
        // on a failure like a fresh download is, though kept for the retry.
        $previewCopy = null;
        $videoUrl = null;
        // The post's source when the author named none: never written into the
        // form, so a failed submission leaves the field as the author left it.
        $linkSource = null;
        // The link the picture or video came from, kept on its file for moderators.
        $takenFrom = null;

        // A link field emptied is no link: the picture is then simply missing.
        if (filled($this->importedImageUrl) && $this->image === null && ! $this->video instanceof UploadedFile) {
            // The link is the client's to set: nothing is fetched for an
            // account that may not post, whatever it sends.
            if (! auth()->user()?->can('create', Post::class)) {
                $this->submitError = __('ui.upload.error_generic');

                return;
            }

            // A link that is no web address is said to be one, not tried and
            // answered with "could not fetch".
            $this->validateOnly('importedImageUrl');

            // The rest of the form before anything is fetched: a post refused
            // for its title or tags costs no download and no read counted
            // against the import limit. The picture is the link's to bring.
            $this->validate(Arr::except($this->rules(), ['image', 'video']));

            try {
                // What the link brings — a picture now, or a video once the
                // post exists — and where it came from, decided by the Action.
                // Imports switched off since the preview are off for it too.
                if (! app(ProjectSettingsManager::class)->featureEnabled('allow_url_imports')) {
                    throw new UrlImportDisabledException;
                }

                // The link its preview read is taken as it came to, once:
                // neither read twice nor counted twice against the import
                // limit, though a site blocked since is blocked for it too.
                // A submit that fails after it reads it again, counted, on
                // the next try; one the form refuses — a missing title — is
                // refused above, before it is taken.
                $cached = trim((string) $this->importedImageUrl) === $this->previewedLink && $this->previewedResolution !== null
                    ? ResolvedMediaLink::fromArray($this->previewedResolution)
                    : null;
                $this->previewedLink = '';
                $this->previewedResolution = null;

                $resolveLink = app(ResolveMediaLinkAction::class);
                $resolved = $cached !== null
                    ? $resolveLink->previewed((string) $this->importedImageUrl, $cached)
                    : $resolveLink->handle(auth()->user(), $this->importedImageUrl);
                $videoUrl = $resolved->videoUrl;
                $imageUrl = $resolved->imageUrl;

                if (blank($this->sourceUrl)) {
                    $linkSource = $resolved->source;
                }

                // The post it came from, or the file's own link when it was one.
                $takenFrom = $resolved->source ?? trim((string) $this->importedImageUrl);

                $this->linksToVideo = $videoUrl !== null;

                if ($imageUrl !== null) {
                    // The copy its preview fetched, when the link is the one
                    // read; otherwise fetched now.
                    $previewCopy = $cached !== null ? $this->linkedPictureFile() : null;
                    $this->image = $previewCopy ?? app(StoreImportedImageAction::class)->download($imageUrl);
                    $importedTempFile = $previewCopy === null ? $this->image : null;
                    $imageSource = ImageInputSource::UrlImport;
                }
            } catch (\Throwable $e) {
                $this->submitError = self::linkError($e);

                return;
            }
        }

        try {
            $this->validate();

            try {
                $post = $createPostAction->handle(auth()->user(), new CreatePostData(
                    title: $this->title,
                    description: $this->description,
                    sourceUrl: filled($this->sourceUrl) ? $this->sourceUrl : $linkSource,
                    tagIds: $this->tagIds,
                    image: $this->video instanceof UploadedFile || $videoUrl !== null ? null : $this->image,
                    imageSource: $imageSource,
                    categoryId: $this->categoryId !== '' ? (int) $this->categoryId : null,
                    authorAnswerOptionIds: $this->selectedAuthorAnswerOptionIds(),
                    video: $this->video instanceof UploadedFile ? $this->video : null,
                    videoUrl: $videoUrl,
                    takenFrom: $videoUrl !== null || $imageSource === ImageInputSource::UrlImport ? $takenFrom : null,
                ));

                $author = auth()->user();

                if ($author instanceof User) {
                    $now = CarbonImmutable::now();
                    app(RecordUserActivityAction::class)->quietly($author, UserActivity::Posted, (int) $post->id, app(GameVisitorResolver::class)->browserHash(), $now);
                    app(SiteFacts::class)->posted($author, $post, $now);
                }

                $this->dispatch('post-uploaded', postId: $post->id);
                // A trusted author's post is published at once; anyone else's
                // waits for a moderator, and a video post waits for its video
                // first. The message says which.
                $this->dispatch('toast', message: match ($post->status) {
                    PostStatus::Published => __('ui.upload.success_published'),
                    PostStatus::Draft => __('ui.upload.success_video_processing'),
                    default => __('ui.upload.success_pending'),
                });

                // The upload is stored now; the temporary one would only wait a
                // day for Livewire's clean-up: up to 95 MB of a video, and of
                // a picture the original, with where it was taken still in it.
                foreach ([$this->video, $this->image] as $upload) {
                    if ($upload instanceof TemporaryUploadedFile) {
                        $upload->delete();
                    }
                }

                // The link's picture is the post's own now: its copy goes too.
                $this->forgetLinkedPicture();

                $this->reset(['title', 'description', 'sourceUrl', 'image', 'video', 'tagIds', 'categoryId', 'knowsCorrectAnswer', 'authorAnswers', 'linkPreview', 'previewedLink', 'previewedResolution', 'linkedPicture']);
                $this->importedImageUrl = null;
                $this->activeTab = 'upload';
                $this->tagSearch = '';
            } catch (RateLimitExceededException $e) {
                $this->submitError = $e->getMessage();
            } catch (ErasedImageException|ErasedVideoException) {
                // Said as it is, and never reported: nothing is wrong with the file or the site.
                $this->submitError = __('ui.upload.error_erased');
            } catch (ImageIngestException $e) {
                report($e);
                $this->submitError = __('ui.upload.error_invalid_image');
            } catch (CannotCreatePostException $e) {
                if ($e->isWaitingForVideos()) {
                    // Of the limit, which is what refused the post: the author may have more videos processing than it.
                    $limit = (int) config('uploads.videos.max_processing_per_author');
                    $this->submitError = trans_choice('ui.upload.error_videos_processing', $limit, ['count' => LocalNumber::format($limit)]);
                } else {
                    report($e);
                    $this->submitError = __('ui.upload.error_generic');
                }
            } catch (VideoIngestException $e) {
                // The file's fault, not the site's: said, never reported.
                $this->submitError = match (true) {
                    $e instanceof VideoTooLongException => __('ui.upload.error_video_too_long', ['seconds' => LocalNumber::format((int) config('uploads.videos.max_duration_seconds'))]),
                    $e instanceof VideoTooLargeException => __('ui.upload.error_video_too_large', ['megabytes' => LocalNumber::format(intdiv((int) config('uploads.videos.max_upload_kilobytes'), 1024))]),
                    default => __('ui.upload.error_invalid_video'),
                };
            } catch (\Throwable $e) {
                report($e);
                $this->submitError = __('ui.upload.error_generic');
            }
        } finally {
            // Runs whether validation itself failed (still propagating past
            // this block for Livewire's normal field-error handling),
            // createPostAction failed, or the submission succeeded — the
            // one thing that's never appropriate is leaving this temp file
            // behind.
            if ($importedTempFile !== null) {
                app(StoreImportedImageAction::class)->cleanup($importedTempFile);

                // On a failure path the success branch's own reset() above
                // never ran, so $this->image would otherwise keep pointing
                // at the file cleanup() just deleted — a retry would try to
                // reuse a now-missing file instead of re-downloading.
                // importedImageUrl is deliberately left untouched so that
                // retry has something to download from.
                if ($this->image === $importedTempFile) {
                    $this->image = null;
                }
            }

            // The preview's copy stays where it is ($linkedPicture), for the
            // retry to take again with the link it came from; $this->image
            // never keeps it, or a retry would post it as a file of its own,
            // its link and where it came from gone.
            if ($previewCopy !== null && $this->image === $previewCopy) {
                $this->image = null;
            }
        }
    }

    /**
     * Pausing uploads in Project settings stops members creating posts, not
     * only the button that opens this form. Content Studio publishes through
     * CreatePostAction on its own and is not paused by it.
     */
    /** What a link that could not be taken says to its author; what is no fault of theirs is reported too. */
    /**
     * The picture a link brings, fetched through the importer posting uses —
     * the safe client, the import switch, the picture types and size limit —
     * and kept among Livewire's temporary uploads, which the form shows and
     * posts as an upload of its own, and clears as it clears them.
     */
    private function copyOfLinkedPicture(string $imageUrl): TemporaryUploadedFile
    {
        $importer = app(StoreImportedImageAction::class);
        $file = $importer->download($imageUrl);

        try {
            $stored = FileUploadConfiguration::storeTemporaryFile($file, FileUploadConfiguration::disk());
        } finally {
            $importer->cleanup($file);
        }

        return TemporaryUploadedFile::createFromLivewire(basename((string) $stored));
    }

    /** What the picture's own rules say of a linked picture — its type, size and dimensions — or null when it passes. */
    private function pictureRefusal(TemporaryUploadedFile $picture): ?string
    {
        $validator = Validator::make(['image' => $picture], ['image' => Arr::except($this->rules()['image'], [0])], UploadRefusals::ofImage('image'), ['image' => __('ui.upload.image')]);

        return $validator->fails() ? $validator->errors()->first('image') : null;
    }

    /** Lets go of the copy of the picture the link last read brought, deleting it: no other link takes it. */
    private function forgetLinkedPicture(): void
    {
        $this->linkedPictureFile()?->delete();
        $this->linkedPicture = '';
    }

    /** The copy of the picture the link last read brings, while it is still among the temporary uploads. */
    private function linkedPictureFile(): ?TemporaryUploadedFile
    {
        if ($this->linkedPicture === '') {
            return null;
        }

        $picture = TemporaryUploadedFile::createFromLivewire($this->linkedPicture);

        return $picture->exists() ? $picture : null;
    }

    private static function linkError(\Throwable $exception): string
    {
        return match (true) {
            $exception instanceof MediaLinkRefusedException, $exception instanceof RateLimitExceededException => $exception->getMessage(),
            $exception instanceof UrlImportDisabledException => __('import.errors.feature_disabled'),
            // A site the administrators blocked in Project settings: not supported here, as any other site we cannot take.
            $exception instanceof ImportDomainBlockedException => __('import.errors.domain_blocked'),
            $exception instanceof UnsafeImportUrlException => __('import.errors.unsafe_url'),
            // The site refused this server (ImportRefusalMonitor counts it,
            // and reports a site that keeps refusing), or answered that the
            // link leads nowhere: the author's to act on, not an error of ours.
            $exception instanceof ImportFetchException && $exception->refusedByTheSite() => __('import.errors.site_refusing'),
            $exception instanceof ImportFetchException && $exception->answeredNoSuchPage() => __('import.errors.fetch_failed'),
            default => (function () use ($exception): string {
                report($exception);

                return __('import.errors.fetch_failed');
            })(),
        };
    }

    /**
     * What the form shows of a link before posting: its picture, or its
     * video's still and length — and an animated GIF's file as itself, the
     * way a GIF chosen from the computer shows, not said to be a video.
     *
     * A picture shows as our own copy, fetched as it was read; a video
     * file's own address plays as it is, as a video chosen from the computer
     * does. A file or a still over plain http is left out — a page over https
     * may not show it — and a GIF's then said to be a video to be taken.
     *
     * @return array{video: bool, image: ?string, play: ?string, duration: ?string}
     */
    private static function previewOf(ResolvedMediaLink $resolved, ?TemporaryUploadedFile $picture = null): array
    {
        $seconds = $resolved->durationSeconds;
        $shown = fn (?string $address): ?string => $address !== null && stripos($address, 'http://') === 0 ? null : $address;
        $image = $picture?->isPreviewable() ? $picture->temporaryUrl() : $shown($resolved->previewStill());

        return [
            'video' => $resolved->isVideo() && ! ($resolved->isGifFile() && $image !== null),
            'image' => $image,
            'play' => $resolved->isVideoFile() ? $shown($resolved->videoUrl) : null,
            'duration' => $seconds === null ? null : intdiv($seconds, 60).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT),
        ];
    }

    private function refuseWhileUploadsArePaused(): void
    {
        abort_unless(app(ProjectSettingsManager::class)->featureEnabled('allow_user_uploads'), 403);
    }

    /** @return array<string, list<string|RequiredIf|Dimensions|Exists|In>> */
    protected function rules(): array
    {
        $imageMimes = implode(',', config('uploads.images.mimes', ['jpg', 'jpeg', 'png', 'webp']));
        $ratingGroups = app(RatingConfigurationManager::class)->activeGroups();

        return [
            'title' => ['required', 'string', 'min:'.PostContentRules::TITLE_MIN_LENGTH, 'max:'.PostContentRules::TITLE_LIMIT],
            'description' => ['nullable', 'string', 'max:'.PostContentRules::DESCRIPTION_LIMIT],
            'image' => [
                // A post needs its picture, unless a video takes its place.
                Rule::requiredIf(fn (): bool => ! $this->video instanceof UploadedFile && ! $this->linksToVideo),
                'nullable',
                'image',
                'mimes:'.$imageMimes,
                'max:'.config('uploads.images.max_kilobytes', 5120),
                Rule::dimensions()
                    ->maxWidth((int) config('uploads.images.max_width', 6000))
                    ->maxHeight((int) config('uploads.images.max_height', 6000)),
            ],
            // What the file really is decides, not its name: ffprobe checks it
            // again before it is stored.
            'video' => [
                'nullable',
                'file',
                'mimetypes:'.implode(',', config('uploads.videos.mimetypes')),
                'max:'.config('uploads.videos.max_upload_kilobytes'),
            ],
            'sourceUrl' => ['nullable', 'url', 'max:'.PostContentRules::SOURCE_URL_LIMIT],
            'importedImageUrl' => ['nullable', 'url:http,https', 'max:'.PostContentRules::SOURCE_URL_LIMIT],
            'tagIds' => ['array', 'max:'.PostContentRules::MOST_TAGS],
            'tagIds.*' => ['integer', 'exists:tags,id'],
            'categoryId' => [
                'nullable',
                'bail',
                'integer',
                Rule::exists('categories', 'id')
                    ->where(fn ($query) => $query->where('is_active', true)),
            ],
            'authorAnswers' => ['array'],
            'authorAnswers.*' => [Rule::in($this->authorAnswerChoices($ratingGroups))],
        ];
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [...UploadRefusals::ofImage('image'), ...UploadRefusals::ofVideo('video')];
    }

    /** @return array<string, string> one tag or answer among several, named as one */
    protected function validationAttributes(): array
    {
        return ['tagIds.*' => __('validation.attributes.tag'), 'authorAnswers.*' => __('validation.attributes.authorAnswers')];
    }

    /**
     * Valid <select> values for author answers: '' (not selected) plus every
     * active option id across all active rating groups. Group/option pairing
     * is enforced by CreatePostAction.
     *
     * @param  Collection<int, RatingGroup>  $ratingGroups
     * @return list<string>
     */
    private function authorAnswerChoices(Collection $ratingGroups): array
    {
        // The author answers in the scale they see, as any visitor votes in it (docs/rating/configurable-voting.md,
        // "Regional scales").
        $scales = app(ViewerRatingScales::class);

        return [
            '',
            ...$ratingGroups->flatMap(fn (RatingGroup $group) => $scales->buttonsOf($group, auth()->user())->modelKeys())
                ->map(fn (mixed $optionId): string => (string) $optionId)
                ->values()
                ->all(),
        ];
    }

    /**
     * @return list<int>
     */
    private function selectedAuthorAnswerOptionIds(): array
    {
        if (! $this->knowsCorrectAnswer) {
            return [];
        }

        return collect($this->authorAnswers)
            ->filter(fn ($optionId): bool => $optionId !== '' && $optionId !== null)
            ->map(fn ($optionId): int => (int) $optionId)
            ->unique()
            ->values()
            ->all();
    }

    /** @param  array{title?: string|null, description?: string|null, imageUrl?: string|null, sourceUrl?: string|null, provider?: string|null}  $preview  as ImportUrlForm::usePreview() sends it */
    #[On('import-preview-selected')]
    public function applyImportPreview(array $preview): void
    {
        $this->title = $preview['title'] ?? $this->title;
        $this->description = $preview['description'] ?? $this->description;
        $this->sourceUrl = $preview['sourceUrl'] ?? $this->sourceUrl;
        $this->importedImageUrl = $preview['imageUrl'] ?? null;
        $this->activeTab = 'upload';
    }

    public function render(ActiveCategoriesQuery $activeCategories): View
    {
        if (! $this->opened) {
            return view('livewire.feed.upload-post-form', ['opened' => false]);
        }

        $ratingGroups = app(RatingConfigurationManager::class)->activeGroups();

        return view('livewire.feed.upload-post-form', [
            'opened' => true,
            'needsConfirmation' => auth()->user()?->needsAddressConfirmation() ?? false,
            'ratingGroups' => $ratingGroups,
            'categories' => $activeCategories->get(),
            'tags' => $this->tags,
            'selectedTags' => $this->selectedTags(),
            'popularTags' => $this->popularTags(),
            'filteredTags' => $this->filteredTags(),
            'unselectedTags' => $this->unselectedTags(),
        ]);
    }

    public function toggleTag(int $tagId): void
    {
        $tagIds = collect($this->tagIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values();

        if ($tagIds->contains($tagId)) {
            $this->tagIds = $tagIds
                ->reject(fn (int $id): bool => $id === $tagId)
                ->values()
                ->all();

            return;
        }

        if ($tagIds->count() >= PostContentRules::MOST_TAGS) {
            return;
        }

        $this->tagIds = $tagIds
            ->push($tagId)
            ->values()
            ->all();

        $this->tagSearch = '';
    }

    private function loadTags(): void
    {
        $this->tags = Tag::query()
            ->withCount('posts')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Tag $tag): array => [
                'id' => $tag->id,
                'name' => $tag->name,
                'posts_count' => $tag->posts_count,
            ])
            ->all();
    }

    /** @return list<array{id: int, name: string, posts_count: int}> */
    private function selectedTags(): array
    {
        $selectedIds = collect($this->tagIds)->map(fn ($id): int => (int) $id)->all();

        return collect($this->tags)
            ->filter(fn (array $tag): bool => in_array((int) $tag['id'], $selectedIds, true))
            ->values()
            ->all();
    }

    /** @return list<array{id: int, name: string, posts_count: int}> */
    private function popularTags(): array
    {
        return collect($this->tags)
            ->sortByDesc(fn (array $tag): int => (int) $tag['posts_count'])
            ->take(4)
            ->values()
            ->all();
    }

    /** @return list<array{id: int, name: string, posts_count: int}> */
    private function filteredTags(): array
    {
        $search = trim($this->tagSearch);
        $tags = collect($this->tags);

        if ($search !== '') {
            $tags = $tags->filter(fn (array $tag): bool => str_contains(
                mb_strtolower($tag['name']),
                mb_strtolower($search),
            ));
        }

        return $tags
            ->take(12)
            ->values()
            ->all();
    }

    /** @return list<array{id: int, name: string, posts_count: int}> */
    private function unselectedTags(): array
    {
        $selectedIds = collect($this->tagIds)->map(fn ($id): int => (int) $id)->all();

        return collect($this->filteredTags())
            ->filter(fn (array $tag): bool => ! in_array((int) $tag['id'], $selectedIds, true))
            ->values()
            ->all();
    }
}
