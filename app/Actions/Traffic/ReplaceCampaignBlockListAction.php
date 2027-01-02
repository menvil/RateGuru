<?php

namespace App\Actions\Traffic;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficConnectorFailure;
use App\Models\TrafficApiConnection;
use App\Models\TrafficBlock;
use App\Models\TrafficBlockListing;
use App\Models\TrafficCampaign;
use App\Services\Traffic\Connectors\BlockDeltaResult;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\ReadsBlockLists;
use App\Services\Traffic\Connectors\ReplacesBlockLists;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Lock;
use Illuminate\Support\Facades\Cache;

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
 *
 * Either is changed by one run at a time (lock()): two that knew the same
 * list would each send it without what the other added.
 */
final class ReplaceCampaignBlockListAction
{
    /** How long a run has a connection's lists, in seconds, as long as it has the connection itself (TrafficSyncNetworksCommand): one that outlives it calls no more. */
    private const int LOCK_SECONDS = 1800;

    /** Why a list the network was sent is known to be as it was: any other failure may be of a list that went through. */
    private const array REFUSED = [TrafficConnectorFailure::Rejected, TrafficConnectorFailure::RateLimited, TrafficConnectorFailure::Auth, TrafficConnectorFailure::LimitReached];

    public function __construct(private readonly ReadTrafficBlockListsAction $lists) {}

    /**
     * One run's hold on a connection's lists, over reading, writing and
     * writing down what came of it — ApplyTrafficBlocksAction's, and the
     * sync's when it reads them, which would else keep a list from before a
     * change as the one shown last.
     */
    public static function lock(TrafficApiConnection $connection): Lock
    {
        $lock = Cache::lock('traffic-block-lists:'.$connection->id, self::LOCK_SECONDS);
        assert($lock instanceof Lock);

        return $lock;
    }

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
        // What stays is asked about first: with it unsaid there is no list to send.
        [$staying, $unsaid] = $connector->listable($session, $level, $kept);
        [$added, $unasked] = $connector->listable($session, $level, $add);

        // Nothing the network could take, and nothing to take off: the list is left as it is.
        if ($added === [] && $kept === $held) {
            return new BlockDeltaResult($add === [], null, $held, unasked: $unasked);
        }

        // One it could have when it was blocked, left out, would be let back in with nobody told.
        if (array_diff($kept, $staying) !== []) {
            throw new ConnectorException($unsaid === [] ? TrafficConnectorFailure::UnexpectedResponse : TrafficConnectorFailure::RateLimited);
        }

        $sent = $this->markSent($campaign, $level, $added);
        $seen = [];

        try {
            [$status, $listed] = $connector->replaceBlockList($session, (string) $campaign->external_id, $level, array_values(array_unique([...$kept, ...$added])));
            $seen = ['block_list_seen' => $listed, 'block_list_seen_at' => CarbonImmutable::now()];
        } catch (ConnectorException $exception) {
            if (in_array($exception->failure, self::REFUSED, true)) {
                // Nothing went: what was marked for this call alone isn't there.
                TrafficBlockListing::query()->where('campaign_id', $campaign->id)->whereIn('block_id', $sent)->update(['maybe_listed' => false]);
            } else {
                // It may have gone through all the same: what the list holds now is read before it is written again.
                $seen = ['block_list_seen_at' => null];
            }

            throw $exception;
        } finally {
            if ($shown) {
                $campaign->forceFill([...$seen, 'block_list_called_at' => CarbonImmutable::now()])->save();
            }
        }

        return new BlockDeltaResult(
            array_diff($add, $listed) === [] && array_intersect($remove, $listed) === [],
            $status,
            $listed,
            dropped: $shown ? array_values(array_diff($kept, $listed)) : [],
            unasked: $unasked,
        );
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

    /**
     * Writes down that the list may hold what is about to go on it, before it
     * goes (TrafficBlockListing::$maybe_listed): should the answer be lost, the
     * run die or fail to write what came of it, an unblock still takes it off
     * there. An answer clears it, and so does a read of the list without it.
     *
     * @param  list<string>  $refs
     * @return list<int> the blocks it wasn't said of already
     */
    private function markSent(TrafficCampaign $campaign, TrafficBlockLevel $level, array $refs): array
    {
        $unsaid = array_values(TrafficBlock::query()->where('source_id', $campaign->source_id)->where('level', $level)->whereIn('ref', $refs)
            ->whereDoesntHave('listings', fn ($listing) => $listing->where('campaign_id', $campaign->id)->where(fn ($sent) => $sent->where('listed', true)->orWhere('maybe_listed', true)))
            ->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

        foreach (array_chunk($unsaid, 500) as $chunk) {
            TrafficBlockListing::query()->upsert(
                array_map(fn (int $id): array => ['block_id' => $id, 'campaign_id' => (int) $campaign->id, 'listed' => false, 'error' => null, 'maybe_listed' => true, 'checked_at' => CarbonImmutable::now()], $chunk),
                ['block_id', 'campaign_id'],
                ['maybe_listed'],
            );
        }

        return $unsaid;
    }

    /** @return list<string> what RateGuru put on a list no call shows, or may have */
    private function sentThere(TrafficCampaign $campaign, TrafficBlockLevel $level): array
    {
        return array_values(TrafficBlockListing::query()->where('campaign_id', $campaign->id)->whereHas('block', fn ($block) => $block->where('level', $level))
            ->with('block:id,ref')->orderBy('block_id')->get()
            ->filter(fn (TrafficBlockListing $listing): bool => $listing->wasSent())
            ->map(fn (TrafficBlockListing $listing): string => (string) $listing->block->ref)->all());
    }
}
