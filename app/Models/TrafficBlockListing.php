<?php

namespace App\Models;

use App\Enums\TrafficConnectorFailure;
use Carbon\CarbonImmutable;
use Database\Factories\TrafficBlockListingFactory;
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
        return $this->listed || TrafficConnectorFailure::tryFrom((string) $this->error)?->passes() === true;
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
