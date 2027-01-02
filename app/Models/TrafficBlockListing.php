<?php

namespace App\Models;

use App\Enums\TrafficConnectorFailure;
use Carbon\CarbonImmutable;
use Database\Factories\TrafficBlockListingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where a block stands on one campaign's list, as RateGuru last wrote or read
 * that list: on it or not. One not on it says why — the network refused it
 * (a TrafficConnectorFailure), it was taken off in the network's panel
 * (TAKEN_OFF), it is on its way there (PENDING), or nothing: never sent
 * there, or taken off by RateGuru. One on it says why taking it off failed,
 * if it did.
 *
 * @property int $id
 * @property int $block_id
 * @property int $campaign_id
 * @property bool $listed
 * @property string|null $error
 * @property bool $maybe_listed whether a list sent whole went there with it and nothing says what came of that: kept apart from why it isn't known to be on the list, or that it is to be sent there again (ReplaceCampaignBlockListAction)
 * @property int|null $request_version which request of its block the campaign answered, on a network whose campaigns are called apart (ApplyTrafficBlocksAction)
 * @property CarbonImmutable $checked_at
 */
class TrafficBlockListing extends Model
{
    /** @use HasFactory<TrafficBlockListingFactory> */
    use HasFactory;

    /** Off the campaign's list since RateGuru last saw it there: taken off in the network's panel. */
    public const string TAKEN_OFF = 'taken_off';

    /**
     * Not on the campaign's list yet, and on its way there alone: a block of
     * RateGuru's own waiting for a campaign that came after it, or whose list
     * was read without it, goes to the campaigns marked so and leaves where it
     * stands on the others as it is (ApplyTrafficBlocksAction).
     */
    public const string PENDING = 'pending';

    protected $table = 'traffic_block_listings';

    /** @var list<string> */
    protected $guarded = ['id'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'block_id' => 'integer',
            'campaign_id' => 'integer',
            'listed' => 'boolean',
            'maybe_listed' => 'boolean',
            'request_version' => 'integer',
            'checked_at' => 'immutable_datetime',
        ];
    }

    /**
     * On the campaign's list, as far as RateGuru can tell: on it, or not
     * known to be on it only because the call putting it there failed while
     * the network was slow, down or busy — a write that may have landed all
     * the same. An unblock takes it off such a list too; a refusal never put
     * it there.
     */
    public function mayBeListed(): bool
    {
        return $this->wasSent() || TrafficConnectorFailure::tryFrom((string) $this->error)?->passes() === true;
    }

    /** On the campaign's list, or sent there whole with nothing known of what came of it: what a list no call shows is known to hold. */
    public function wasSent(): bool
    {
        return $this->listed || $this->maybe_listed;
    }

    /**
     * Takes back the marks that have blocks sent to the campaigns they are
     * missing from (PENDING). A listing that says no more goes; one of a
     * campaign that may have been sent the block already is kept for that.
     *
     * @param  array<int, int>  $blockIds
     */
    public static function takeBackMarks(array $blockIds): void
    {
        $marks = fn (): Builder => self::query()->whereIn('block_id', $blockIds)->where('error', self::PENDING);
        $marks()->where('maybe_listed', false)->delete();
        $marks()->update(['error' => null]);
    }

    /** @return BelongsTo<TrafficBlock, $this> */
    public function block(): BelongsTo
    {
        return $this->belongsTo(TrafficBlock::class, 'block_id');
    }

    /** @return BelongsTo<TrafficCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(TrafficCampaign::class, 'campaign_id');
    }
}
