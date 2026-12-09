<?php

namespace App\Livewire\Admin;

use App\Models\MediaAsset;
use App\Queries\Media\MediaRatingStatusQuery;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The line in the Post step's media card saying whether the media is rated
 * SFW or NSFW, and by whom — or why it is not yet (MediaRatingStatusQuery),
 * beside the moderator's Mark SFW and Mark NSFW, which stay the page's.
 *
 * A component of its own, so that while a check is still on its way it
 * alone is read again every few seconds — never the editor, whose draft is
 * left as typed — and stops once the check has answered or could no longer
 * be running. The page draws it afresh for every media and every rating it
 * shows, and every request checks that the viewer may still manage plans.
 */
final class StudioPlanMediaRating extends Component
{
    /** Seconds between reads while a check is on its way. */
    public const POLL_SECONDS = 5;

    /** The saved media the editor shows. */
    #[Locked]
    public int $mediaAssetId = 0;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage-studio-plans'), 403);
    }

    public function mount(int $mediaAssetId): void
    {
        $this->mediaAssetId = $mediaAssetId;
    }

    public function render(): View
    {
        $asset = MediaAsset::query()->find($this->mediaAssetId);

        return view('livewire.admin.studio-plan-media-rating', [
            'status' => $asset !== null ? app(MediaRatingStatusQuery::class)->of($asset) : null,
            'rated' => $asset?->content_rating->label() ?? '',
            'poll' => self::POLL_SECONDS,
        ]);
    }
}
