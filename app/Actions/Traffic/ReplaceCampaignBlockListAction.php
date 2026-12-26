<?php

namespace App\Actions\Traffic;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficConnectorFailure;
use App\Models\TrafficBlockListing;
use App\Models\TrafficCampaign;
use App\Services\Traffic\Connectors\BlockDeltaResult;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\ReadsBlockLists;
use App\Services\Traffic\Connectors\ReplacesBlockLists;
use Carbon\CarbonImmutable;

/**
 * Changes one campaign's block list on a network that takes it only whole
 * (docs/architecture/traffic.md, "Lists sent whole"): what it is known to
 * hold, with what is to go on and without what is to come off.
 *
 * Where the network shows the list, but takes one call about it in a while,
 * known is what it showed last, no longer ago than two such whiles: a list
 * not seen lately is read, and written at the campaign's next turn, never
 * from what RateGuru remembers. Where no call shows it, known is what
 * RateGuru put there, a spot whose sending may have gone through among it.
 */
final class ReplaceCampaignBlockListAction
{
    public function __construct(private readonly ReadTrafficBlockListsAction $lists) {}

    /**
     * @param  list<string>  $add
     * @param  list<string>  $remove
     * @param  int|null  $everyMinutes  how often the campaign's list may be called about, where the network says
     * @return BlockDeltaResult|null null while the change waits for the campaign's turn
     *
     * @throws ConnectorException
     */
    public function handle(ReplacesBlockLists $connector, ConnectorSession $session, int $campaignId, TrafficBlockLevel $level, array $add, array $remove, ?int $everyMinutes): ?BlockDeltaResult
    {
        // Read as it is now: another run, whose list this one would undo, may have been here since the blocks were.
        $campaign = TrafficCampaign::query()->findOrFail($campaignId);
        $shown = $connector instanceof ReadsBlockLists;
        $now = CarbonImmutable::now();

        if ($shown && $campaign->blockListWritableAt((int) $everyMinutes, $now)->isAfter($now)) {
            if ($campaign->blockListCallableAt((int) $everyMinutes, $now)->lessThanOrEqualTo($now)) {
                $this->look($connector, $session, $campaign, $level);
            }

            return null;
        }

        $held = $shown ? $campaign->block_list_seen ?? [] : $this->sentThere($campaign, $level);
        $kept = array_values(array_diff($held, $remove));
        $added = $connector->listable($session, $level, $add);

        // Nothing the network could take, and nothing to take off: the list is left as it is.
        if ($added === [] && $kept === $held) {
            return new BlockDeltaResult($add === [], null, $held);
        }

        $seen = [];

        try {
            [$status, $listed] = $connector->replaceBlockList($session, (string) $campaign->external_id, $level, array_values(array_unique([...$kept, ...$added])));
            $seen = ['block_list_seen' => $listed, 'block_list_seen_at' => CarbonImmutable::now()];
        } finally {
            if ($shown) {
                $campaign->forceFill([...$seen, 'block_list_called_at' => CarbonImmutable::now()])->save();
            }
        }

        return new BlockDeltaResult(array_diff($add, $listed) === [] && array_intersect($remove, $listed) === [], $status, $listed, $shown ? array_values(array_diff($kept, $listed)) : []);
    }

    /**
     * Reads the list, so the campaign's next turn can write it. A network
     * slow, down or busy is asked again at that turn.
     *
     * @throws ConnectorException why there is no list to write from
     */
    private function look(ReadsBlockLists $connector, ConnectorSession $session, TrafficCampaign $campaign, TrafficBlockLevel $level): void
    {
        $external = (string) $campaign->external_id;
        $read = $this->lists->read((int) $campaign->source_id, $connector, $session, $level, [$external => (int) $campaign->id]);

        if (! isset($read->lists[$external]) && $read->failure?->failure->passes() !== true) {
            throw $read->failure ?? new ConnectorException(TrafficConnectorFailure::Rejected);
        }
    }

    /** @return list<string> what RateGuru put on a list no call shows, or may have */
    private function sentThere(TrafficCampaign $campaign, TrafficBlockLevel $level): array
    {
        return TrafficBlockListing::query()->where('campaign_id', $campaign->id)->whereHas('block', fn ($block) => $block->where('level', $level))
            ->with('block:id,ref')->orderBy('block_id')->get()
            ->filter(fn (TrafficBlockListing $listing): bool => $listing->mayBeListed())
            ->map(fn (TrafficBlockListing $listing): string => (string) $listing->block->ref)->values()->all();
    }
}
