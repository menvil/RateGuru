<?php

namespace App\Livewire\Admin;

use App\Actions\Media\RetryFailedUploadAction;
use App\Enums\MediaKind;
use App\Enums\MediaType;
use App\Enums\PostStatus;
use App\Exceptions\Media\CannotRetryUploadException;
use App\Filament\Resources\Posts\Pages\ListPosts;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Filament\Support\ModerationListFormat;
use App\Jobs\RunMediaAuditJob;
use App\Models\MediaAsset;
use App\Models\User;
use App\Queries\Media\FailedUploadsQuery;
use App\Services\Media\FailedMediaJobReader;
use App\Services\Media\FailedMediaJobRecord;
use App\Support\Media\FailedUpload;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Media diagnostics' Failed videos and photos: each upload that was not made
 * ready, with why, what waits for it, and Retry where trying again is of use
 * (FailedUploadsQuery, RetryFailedUploadAction). An audit that failed to run
 * is listed among them, with nothing to retry: Run full audit starts another.
 *
 * Read again when Processing counts other failures than before, so it shows
 * a new one without the page being reloaded.
 */
final class FailedUploads extends Component
{
    /** How many are shown before Show more, and how many more it shows. */
    public const int STEP = 10;

    #[Locked]
    public int $shown = self::STEP;

    public function boot(): void
    {
        abort_unless(Gate::allows('view-media-diagnostics'), 403);
    }

    /** Only to be drawn anew. */
    #[On('refresh-media-diagnostics')]
    #[On('media-failures-changed')]
    public function readAgain(): void {}

    public function showMore(): void
    {
        $this->shown += self::STEP;
    }

    public function retry(int $assetId, RetryFailedUploadAction $retry): void
    {
        try {
            $retry->handle(self::admin(), $assetId);
        } catch (CannotRetryUploadException $exception) {
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        $this->dispatch('media-upload-retried');
        $this->toast("Upload #{$assetId} is being tried again");
    }

    public function retryAll(FailedUploadsQuery $failed, RetryFailedUploadAction $retry): void
    {
        $started = 0;
        $refused = 0;

        foreach ($failed->recent() as $upload) {
            if (! $upload->canRetry()) {
                continue;
            }

            try {
                $retry->handle(self::admin(), (int) $upload->asset->id);
                $started++;
            } catch (CannotRetryUploadException) {
                $refused++;
            }
        }

        $this->dispatch('media-upload-retried');
        $this->toast(
            number_format($started).' '.Str::plural('upload', $started).' '.($started === 1 ? 'is' : 'are').' being tried again'.($refused > 0 ? ' · '.number_format($refused).' could not be' : ''),
            $refused > 0 ? 'info' : 'success',
        );
    }

    public function render(FailedUploadsQuery $failed, FailedMediaJobReader $jobs): View
    {
        $uploads = $failed->recent();
        $rows = [
            ...array_map(fn (FailedUpload $upload): array => self::row($upload), $uploads),
            ...array_map(
                fn (FailedMediaJobRecord $job): array => [
                    'key' => 'audit-'.$job->uuid, 'what' => 'Media audit', 'assetId' => null, 'at' => $job->failedAt, 'failedAt' => ModerationListFormat::when($job->failedAt),
                    'for' => null, 'from' => null, 'reason' => $job->exceptionSummary, 'retry' => false, 'note' => 'Run full audit starts another.',
                ],
                array_values(array_filter($jobs->recentMediaJobFailures(), fn (FailedMediaJobRecord $job): bool => $job->jobClass === RunMediaAuditJob::class)),
            ),
        ];
        usort($rows, fn (array $one, array $other): int => $other['at'] <=> $one['at']);

        return view('livewire.admin.failed-uploads', [
            'rows' => array_slice($rows, 0, $this->shown),
            'more' => max(0, count($rows) - $this->shown),
            'retryAll' => count(array_filter($uploads, fn (FailedUpload $upload): bool => $upload->canRetry())) > 1,
        ]);
    }

    /** @return array<string, mixed> */
    private static function row(FailedUpload $upload): array
    {
        return [
            'key' => 'upload-'.$upload->asset->id,
            'what' => self::whatItIs($upload->asset),
            'assetId' => (int) $upload->asset->id,
            'at' => $upload->failedAt,
            'failedAt' => ModerationListFormat::when($upload->failedAt),
            'for' => self::whatItIsFor($upload),
            'from' => self::from($upload->asset),
            'reason' => $upload->reason,
            'retry' => $upload->canRetry(),
            'note' => $upload->whyNotRetried,
        ];
    }

    private static function whatItIs(MediaAsset $asset): string
    {
        return match (true) {
            $asset->media_type === MediaType::Video => 'Video',
            $asset->media_type === MediaType::Animation => 'GIF',
            $asset->kind === MediaKind::Avatar => 'Avatar',
            $asset->kind === MediaKind::Medal => 'Medal picture',
            default => 'Photo',
        };
    }

    /** @return array{label: string, url: ?string} */
    private static function whatItIsFor(FailedUpload $upload): array
    {
        if ($upload->post !== null) {
            $title = Str::limit((string) $upload->post->title, 60);
            $by = $upload->post->user?->username !== null ? ' by @'.$upload->post->user->username : '';

            return [
                'label' => ($upload->post->status === PostStatus::Draft ? 'Draft post #' : 'Post #').$upload->post->id.($title !== '' ? " “{$title}”" : '').$by,
                'url' => ListPosts::getUrl(['status' => 'all', 'q' => '#'.$upload->post->id]),
            ];
        }

        if ($upload->plan !== null) {
            $title = Str::limit((string) $upload->plan->title, 60);

            return ['label' => 'Content Studio plan #'.$upload->plan->id.($title !== '' ? " “{$title}”" : ''), 'url' => EditStudioPlan::getUrl(['record' => $upload->plan->id])];
        }

        return ['label' => $upload->asset->owner?->username !== null ? 'Uploaded by @'.$upload->asset->owner->username : 'No post or plan shows it', 'url' => null];
    }

    /** @return array{url: string, host: string}|null the page or file it was taken from */
    private static function from(MediaAsset $asset): ?array
    {
        $url = (string) $asset->takenFrom();
        $host = (string) parse_url($url, PHP_URL_HOST);

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) && $host !== ''
            ? ['url' => $url, 'host' => (string) preg_replace('/^www\./', '', strtolower($host))]
            : null;
    }

    private static function admin(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function toast(string $message, string $tone = 'success'): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: $tone, action: null);
    }
}
