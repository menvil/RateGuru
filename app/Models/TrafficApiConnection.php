<?php

namespace App\Models;

use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Services\Traffic\Connectors\ConnectorDescription;
use Carbon\CarbonImmutable;
use Database\Factories\TrafficApiConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A source's connection to its network's API. The credentials are encrypted
 * with the application key, hidden from every array and JSON form of the
 * model, and read only by the connector.
 *
 * @property int $id
 * @property int $source_id
 * @property TrafficConnector $connector
 * @property array<string, mixed>|null $credentials
 * @property string|null $account_label
 * @property CarbonImmutable|null $connected_at when its key was typed in; null for one never known
 * @property TrafficConnectionStatus $status
 * @property CarbonImmutable|null $last_synced_at
 * @property CarbonImmutable|null $next_sync_at
 * @property CarbonImmutable|null $campaigns_synced_at
 * @property CarbonImmutable|null $block_lists_read_at
 * @property string|null $block_lists_error why the last read of the campaigns' block lists failed, a TrafficConnectorFailure
 * @property string|null $block_lists_error_campaign the campaign, by the network's ID, whose list that read couldn't read
 * @property bool $may_replace_block_lists whether an administrator let RateGuru replace campaigns' block lists it can't read
 * @property string|null $spend_closed_through
 * @property string|null $backfill_cursor
 * @property int $day_turn whose turn it is among its days, for a network that gives few reports an hour
 * @property string|null $unpaid_day the day its network named no spend for though its clicks came
 * @property string|null $country_cursor
 * @property string|null $last_error
 * @property int $failures
 * @property int $connected_by_user_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class TrafficApiConnection extends Model
{
    /** @use HasFactory<TrafficApiConnectionFactory> */
    use HasFactory;

    protected $table = 'traffic_api_connections';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['credentials'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source_id' => 'integer',
            'connector' => TrafficConnector::class,
            'credentials' => 'encrypted:array',
            'status' => TrafficConnectionStatus::class,
            'connected_at' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
            'next_sync_at' => 'immutable_datetime',
            'campaigns_synced_at' => 'immutable_datetime',
            'block_lists_read_at' => 'immutable_datetime',
            'may_replace_block_lists' => 'boolean',
            'failures' => 'integer',
            'day_turn' => 'integer',
            'connected_by_user_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The day its key stops working at the latest, for a network whose keys
     * live so long and no longer: counted from the day it was typed in, as
     * the network doesn't tell when it was made. Null for a key that lives
     * for ever, or once it is forgotten.
     */
    public function keyEndsOn(): ?CarbonImmutable
    {
        $days = ConnectorDescription::of($this->connector)->keyLivesDays;

        return $days === null || $this->connected_at === null || $this->status === TrafficConnectionStatus::Disconnected ? null : $this->connected_at->addDays($days);
    }

    /** @return BelongsTo<TrafficSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(TrafficSource::class, 'source_id');
    }
}
