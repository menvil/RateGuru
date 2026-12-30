<?php

namespace App\Livewire\Admin;

use App\Filament\Support\ModerationListFormat;
use App\Queries\Media\MediaProcessingQuery;
use App\Support\Media\MediaProcessingFigures;
use Carbon\CarbonInterval;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Media diagnostics' Processing: how many videos and pictures are being made
 * ready, are stuck, were made ready or failed over the last day, and how long
 * it usually takes (MediaProcessingQuery).
 *
 * A component of its own, so that it alone is read again every half minute
 * while it is on screen. When the failures it counts change it says so, for
 * the list of them (FailedUploads) to be read again too.
 */
final class MediaProcessing extends Component
{
    /** Seconds between reads while the block is on screen. */
    public const int POLL_SECONDS = 30;

    /** The failures the previous read found: how many, and when the last ones were; null before the first. */
    #[Locked]
    public ?string $failuresShown = null;

    public function boot(): void
    {
        abort_unless(Gate::allows('view-media-diagnostics'), 403);
    }

    /** Refresh in the top bar, or an upload tried again: only to be drawn anew. */
    #[On('refresh-media-diagnostics')]
    #[On('media-upload-retried')]
    public function readAgain(): void {}

    public function render(MediaProcessingQuery $query): View
    {
        $videos = $query->videos();
        $photos = $query->photos();
        $failures = implode('|', [$videos->failed(), $videos->lastFailedAt?->getTimestamp(), $photos->failed(), $photos->lastFailedAt?->getTimestamp()]);

        if ($this->failuresShown !== null && $this->failuresShown !== $failures) {
            $this->dispatch('media-failures-changed');
        }

        $this->failuresShown = $failures;

        return view('livewire.admin.media-processing', [
            'groups' => [
                ['key' => 'videos', 'title' => 'Videos and GIFs', 'tiles' => self::tiles($videos)],
                ['key' => 'photos', 'title' => 'Photos', 'tiles' => self::tiles($photos)],
            ],
        ]);
    }

    /** @return list<array{label: string, value: string, note: string, badge: ?array{label: string, tone: string}, listed?: bool}> listed: the list further down has them */
    private static function tiles(MediaProcessingFigures $figures): array
    {
        $day = 'in '.MediaProcessingQuery::WINDOW_HOURS.' h';
        $broken = $figures->failedDownloads + $figures->failedProcessing;

        return [
            ['label' => 'In progress', 'value' => number_format($figures->inProgress()), 'note' => self::progress($figures), 'badge' => null],
            [
                'label' => 'Stuck',
                'value' => number_format($figures->stuck),
                'note' => $figures->stuckSince !== null
                    ? 'The oldest waits '.ModerationListFormat::age($figures->stuckSince)
                    : 'None waits longer than '.self::span($figures->stuckAfterMinutes * 60),
                'badge' => $figures->stuck > 0 ? ['label' => 'Warning', 'tone' => 'warning'] : null,
            ],
            ['label' => 'Ready '.$day, 'value' => number_format($figures->done), 'note' => $figures->lastDoneAt !== null ? 'The last one '.ModerationListFormat::when($figures->lastDoneAt) : 'None yet', 'badge' => null],
            // A file that breaks the upload rules is its author's to replace, not a fault here.
            ['label' => 'Failed '.$day, 'value' => number_format($figures->failed()), 'note' => self::failures($figures), 'badge' => $broken > 0 ? ['label' => 'Failed', 'tone' => 'danger'] : null, 'listed' => $figures->failed() > 0],
            ['label' => 'Usual time', 'value' => $figures->usualSeconds !== null ? self::span($figures->usualSeconds) : '—', 'note' => 'From upload to ready', 'badge' => null],
        ];
    }

    private static function progress(MediaProcessingFigures $figures): string
    {
        $waits = $figures->waitingSince !== null ? ', the oldest '.ModerationListFormat::age($figures->waitingSince) : '';

        return match (true) {
            $figures->inProgress() === 0 => 'Nothing waits',
            $figures->working === null => 'Waiting or being made'.$waits,
            default => implode(' · ', array_filter([
                $figures->working > 0 ? number_format($figures->working).' being made' : null,
                $figures->waiting > 0 ? number_format($figures->waiting).' waiting'.$waits : null,
            ])),
        };
    }

    private static function failures(MediaProcessingFigures $figures): string
    {
        return implode(' · ', array_filter([
            $figures->failedDownloads > 0 ? number_format($figures->failedDownloads).' not taken from a link' : null,
            $figures->failedProcessing > 0 ? number_format($figures->failedProcessing).' not processed' : null,
            $figures->refused > 0 ? number_format($figures->refused).' against the upload rules' : null,
        ])) ?: 'None';
    }

    /** “45s”, “2m 10s”, “3h”. */
    private static function span(int $seconds): string
    {
        return $seconds < 1 ? 'Under 1s' : CarbonInterval::seconds($seconds)->cascade()->forHumans(['short' => true, 'parts' => 2]);
    }
}
