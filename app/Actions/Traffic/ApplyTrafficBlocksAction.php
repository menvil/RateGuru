<?php

namespace App\Actions\Traffic;

use App\Actions\Traffic\Concerns\LocksTrafficRecords;
use App\Enums\TrafficActor;
use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficBlockMethod;
use App\Enums\TrafficBlockNetworkState;
use App\Enums\TrafficCampaignStatus;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnectorFailure;
use App\Models\TrafficApiConnection;
use App\Models\TrafficBlock;
use App\Models\TrafficBlockEvent;
use App\Models\TrafficBlockListing;
use App\Models\TrafficCampaign;
use App\Services\Traffic\Connectors\BlockDeltaResult;
use App\Services\Traffic\Connectors\ConnectorDescription;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\EditsBlockLists;
use App\Services\Traffic\Connectors\ReplacesBlockLists;
use App\Support\Traffic\Blocking\BlockStanding;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Applies the blocks waiting for a source's network — to the campaign each
 * names, or every campaign of the source not archived, or only those a
 * block was missing from and is marked for (TrafficBlockListing::PENDING),
 * its standing on the others kept — one change per campaign with the sites
 * or zones it is to get, and takes the ones being unblocked
 * off the campaigns whose lists hold them (docs/architecture/traffic.md,
 * "Blocking"). Each site or zone is judged on its own by the list each
 * campaign reads back, and where it stands on each is kept
 * (TrafficBlockListing): on every list it is applied, on some partial, on
 * none failed with the reason (`network_error` keeps the
 * TrafficConnectorFailure, or `no_campaign`); one unblocked goes once no
 * list holds it, and stays with the reason where one still does — one found
 * in the network's panel stays blocked there (BlockStanding). A call
 * the network refused changed nothing: a list that held a site holds it
 * still. One that failed only because the network was slow, down or busy
 * may have landed all the same, so an unblock takes the site off that list
 * too (TrafficBlockListing::mayBeListed()). One
 * line of the log per batch, with the HTTP code and how many campaigns took
 * it all, saying whether it went all the way or part of it. Safe to repeat:
 * each change reads the list first, and never touches a site or zone it
 * isn't adding or taking off.
 *
 * A network that takes a campaign's list only whole is sent it by
 * ReplaceCampaignBlockListAction. Where it takes a call about a list in a
 * while, its campaigns come up each in its turn: a block is sent to those
 * whose turn it is and waits as it was for the others, each remembered for
 * the request it answered (TrafficBlockListing::$request_version); one the
 * network was slow, down or busy to take waits for the campaign's next turn
 * too, and nothing fails for having to wait. Written from what was there
 * before, such a list bears no other run at once: one run at a time has a
 * connection's (ReplaceCampaignBlockListAction::lock()), and it asks before
 * each campaign whether it still may.
 */
final class ApplyTrafficBlocksAction
{
    use LocksTrafficRecords;

    public function __construct(private readonly ConnectorRegistry $registry, private readonly ReplaceCampaignBlockListAction $whole) {}

    public function handle(TrafficApiConnection $connection): void
    {
        if ($connection->status !== TrafficConnectionStatus::Connected) {
            return;
        }

        $connector = $this->registry->connector($connection->connector);

        if ($connector instanceof EditsBlockLists) {
            $this->send($connection, $connector);
        } elseif ($connector instanceof ReplacesBlockLists) {
            // Held from before the blocks are read until where they stand is written. Another run's: the blocks wait for the next.
            $lock = ReplaceCampaignBlockListAction::lock($connection);
            $lock->get(fn () => $this->send($connection, $connector, $lock));
        }
    }

    /** @param  Lock|null  $lock  the run's own over the connection's lists, where they go whole */
    private function send(TrafficApiConnection $connection, EditsBlockLists|ReplacesBlockLists $connector, ?Lock $lock = null): void
    {
        $read = fn (): Collection => TrafficBlock::query()->where('source_id', $connection->source_id)
            ->whereIn('network_state', [TrafficBlockNetworkState::Pending, TrafficBlockNetworkState::Removing])
            ->with('listings')->orderBy('id')->get();
        $blocks = $read();

        if ($blocks->isEmpty()) {
            return;
        }

        // The credentials as stored when the turn began: a reconnect stores
        // new ones and a disconnect none, so a turn that outlived either is no
        // longer the connection's, and stops before its next call to the
        // network and never writes its session back (as SyncTrafficNetworkAction).
        $fence = $connection->getRawOriginal('credentials');

        try {
            $session = new ConnectorSession($connection->credentials ?? []);
        } catch (DecryptException) {
            return;
        }

        if ($this->registry->replacesListsUnread($connection->connector)) {
            if (! $this->stillTheConnection($connection, $fence)) {
                return;
            }

            // A list nothing shows is replaced: what is marked here by hand is on it, as far as the administrator said, and goes along.
            $this->takeMarksAlong((int) $connection->source_id, array_values($blocks->map(fn (TrafficBlock $block): TrafficBlockLevel => $block->level)->unique()->all()));
            $blocks = $read();
        }

        // A run that outlives its lock may have another beside it.
        $mayGoOn = function () use ($lock, $connection, &$fence): bool {
            return $lock === null || ($lock->isOwnedByCurrentProcess() && $this->stillTheConnection($connection, $fence));
        };
        $campaigns = TrafficCampaign::query()->where('source_id', $connection->source_id)->orderBy('id')->get(['id', 'external_id', 'status']);
        // Every campaign's ID with the network, archived ones too — a list that holds a block being unblocked is one to take it off — and those a block is sent to.
        $external = $campaigns->mapWithKeys(fn (TrafficCampaign $campaign): array => [(int) $campaign->id => (string) $campaign->external_id])->all();
        $running = array_values($campaigns->where('status', '!=', TrafficCampaignStatus::Archived)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

        foreach ($blocks->groupBy(fn (TrafficBlock $block): string => $block->level->value.'|'.($block->campaign_id ?? '*')) as $group) {
            if (! $this->stillTheConnection($connection, $fence)) {
                return;
            }

            $this->apply($connection, $connector, $session, $group->values(), $external, $running, $mayGoOn);

            if ($session->changed() && ! $this->keepSession($connection, $fence, $session)) {
                return;
            }
        }
    }

    /**
     * Blocks marked by hand become RateGuru's own, sent through the API with those waiting.
     *
     * @param  list<TrafficBlockLevel>  $levels
     */
    private function takeMarksAlong(int $sourceId, array $levels): void
    {
        DB::transaction(function () use ($sourceId, $levels): void {
            $this->lockSource($sourceId);
            TrafficBlock::query()->where('source_id', $sourceId)->whereIn('level', $levels)->where('network_state', TrafficBlockNetworkState::ByHand)
                ->increment('request_version', 1, ['network_state' => TrafficBlockNetworkState::Pending, 'method' => TrafficBlockMethod::Api]);
        });
    }

    /** Whether the connection is still connected with the credentials the turn began with, and may replace lists, where no call shows them. */
    private function stillTheConnection(TrafficApiConnection $connection, mixed $fence): bool
    {
        $current = TrafficApiConnection::query()->whereKey($connection->id)->first();

        return $current !== null
            && $current->status === TrafficConnectionStatus::Connected
            && $current->getRawOriginal('credentials') === $fence
            && ($current->may_replace_block_lists || ! $this->registry->replacesListsUnread($current->connector));
    }

    /**
     * Stores the session the network renewed, on the connection locked as it
     * was when the turn began — never over one reconnected or disconnected
     * meanwhile — and moves the fence to what it stored.
     *
     * @return bool whether it was still the connection's to store
     */
    private function keepSession(TrafficApiConnection $connection, mixed &$fence, ConnectorSession $session): bool
    {
        return DB::transaction(function () use ($connection, &$fence, $session): bool {
            $current = TrafficApiConnection::query()->whereKey($connection->id)->lockForUpdate()->first();

            if ($current === null || $current->status !== TrafficConnectionStatus::Connected || $current->getRawOriginal('credentials') !== $fence) {
                return false;
            }

            $current->forceFill(['credentials' => $session->credentials()]);

            // The same credentials stored again would be ciphered anew and
            // written nowhere — saving them still takes the new cipher for the
            // stored one, and the fence would then stop every batch after.
            if ($current->isDirty('credentials')) {
                $current->save();
                $connection->setRawAttributes($current->getAttributes(), true);
                $fence = $current->getRawOriginal('credentials');
            }

            return true;
        });
    }

    /**
     * One batch: the blocks of a level for one campaign, or for every one.
     *
     * @param  Collection<int, TrafficBlock>  $group
     * @param  array<int, string>  $external  each campaign's ID with the network
     * @param  list<int>  $running  the campaigns not archived
     * @param  callable(): bool  $mayGoOn  asked before each campaign whether it may still be called
     */
    private function apply(TrafficApiConnection $connection, EditsBlockLists|ReplacesBlockLists $connector, ConnectorSession $session, Collection $group, array $external, array $running, callable $mayGoOn): void
    {
        $first = $group->first();
        // Where the campaigns come up each in its turn, those that answered this request of the block already are done with it.
        $everyMinutes = $connector instanceof ReplacesBlockLists ? ConnectorDescription::of($connection->connector)->blockListsEveryMinutes : null;
        $unanswered = fn (TrafficBlock $block, array $ids): array => $everyMinutes === null ? $ids
            : array_values(array_filter($ids, fn (int $id): bool => $block->listings->firstWhere('campaign_id', $id)?->request_version !== $block->request_version));
        $targets = $first->campaign_id === null ? $running : array_values(array_intersect($running, [(int) $first->campaign_id]));
        $pending = $group->where('network_state', TrafficBlockNetworkState::Pending)->values();
        $removing = $group->where('network_state', TrafficBlockNetworkState::Removing)->values();
        // A block waiting goes to the running campaigns marked for it alone — those it was missing from (QueueMissingTrafficBlocksAction) —
        // and keeps where it stands on the others; any other, to every running campaign it is for.
        $marked = $pending->mapWithKeys(fn (TrafficBlock $block): array => [(int) $block->id => $block->listings->where('error', TrafficBlockListing::PENDING)->pluck('campaign_id')->map(fn (mixed $id): int => (int) $id)->values()->all()])->all();
        $to = $pending->mapWithKeys(fn (TrafficBlock $block): array => [(int) $block->id => $unanswered($block, $marked[(int) $block->id] === [] ? $targets : array_values(array_intersect($targets, $marked[(int) $block->id])))])->all();
        // A block being unblocked comes off the campaigns whose lists hold it, or may — an add that failed only because the network was slow,
        // down or busy may have landed; while where it stands isn't known, off every running one it is for — or the one it names, ended or
        // not, as it was put there. Where lists go whole, each is written down before it goes: one that nothing says so of was never sent.
        $from = $removing->mapWithKeys(fn (TrafficBlock $block): array => [(int) $block->id => $unanswered($block, array_values(array_filter(
            match (true) {
                $connector instanceof ReplacesBlockLists => $block->listings->filter(fn (TrafficBlockListing $listing): bool => $listing->wasSent())->pluck('campaign_id')->map(fn (mixed $id): int => (int) $id)->all(),
                $block->listings->isNotEmpty() => $block->listings->filter(fn (TrafficBlockListing $listing): bool => $listing->mayBeListed())->pluck('campaign_id')->map(fn (mixed $id): int => (int) $id)->all(),
                $block->campaign_id !== null => [(int) $block->campaign_id],
                default => $targets,
            },
            fn (int $id): bool => isset($external[$id]),
        )))])->all();
        $calls = array_values(array_unique([...array_merge([], ...array_values($to)), ...array_merge([], ...array_values($from))]));
        sort($calls);

        /** @var array<int, BlockDeltaResult|ConnectorException> $results */
        $results = [];
        // The campaigns whose turn hasn't come, or came to nothing for now.
        $later = [];

        foreach ($calls as $campaignId) {
            if (! $mayGoOn()) {
                $later[] = $campaignId;

                continue;
            }

            $add = array_values($pending->filter(fn (TrafficBlock $block): bool => in_array($campaignId, $to[(int) $block->id], true))->map(fn (TrafficBlock $block): string => (string) $block->ref)->all());
            $remove = array_values($removing->filter(fn (TrafficBlock $block): bool => in_array($campaignId, $from[(int) $block->id], true))->map(fn (TrafficBlock $block): string => (string) $block->ref)->all());

            try {
                $result = $connector instanceof ReplacesBlockLists
                    ? $this->whole->handle($connector, $session, $campaignId, $first->level, $add, $remove, $everyMinutes)
                    : $connector->applyBlockDelta($session, $external[$campaignId], $first->level, $add, $remove);
            } catch (ConnectorException $exception) {
                $result = $exception;
            }

            if ($result === null || ($everyMinutes !== null && $result instanceof ConnectorException && $result->failure->passes())) {
                $later[] = $campaignId;
            }

            if ($result !== null) {
                $results[$campaignId] = $result;
            }
        }

        // The blocks that wait on as they are, a campaign still to have them. The batch is what the campaigns called now were sent.
        $waits = $later === [] ? [] : $group->filter(fn (TrafficBlock $block): bool => array_intersect($to[(int) $block->id] ?? $from[(int) $block->id], $later) !== [])->pluck('id')->all();

        if ($later !== []) {
            $calls = array_keys($results);
            $called = fn (array $ids): array => array_values(array_intersect($ids, $calls));
            [$to, $from] = [array_map($called, $to), array_map($called, $from)];
            $batch = fn (TrafficBlock $block): bool => ! in_array($block->id, $waits, true) || ($to[(int) $block->id] ?? $from[(int) $block->id]) !== [];
            [$group, $pending, $removing] = [$group->filter($batch)->values(), $pending->filter($batch)->values(), $removing->filter($batch)->values()];

            if ($group->isEmpty()) {
                return;
            }
        }

        $listings = [];
        $now = now();
        $row = fn (TrafficBlock $block, int $campaignId, bool $listed, ?string $error): array => ['block_id' => (int) $block->id, 'campaign_id' => $campaignId, 'listed' => $listed, 'error' => $error, 'checked_at' => $now,
            'request_version' => $everyMinutes === null || in_array($campaignId, $later, true) ? null : $block->request_version,
            // Only an answer says what came of a list sent whole.
            ...($results[$campaignId] instanceof BlockDeltaResult ? ['maybe_listed' => false] : [])];

        foreach ($pending as $block) {
            foreach ($to[(int) $block->id] as $campaignId) {
                $result = $results[$campaignId];

                // Marked for this campaign alone, it stays so until the campaign answers — and said to be there, maybe, beside that.
                if (in_array($campaignId, $later, true) && $marked[(int) $block->id] !== []) {
                    continue;
                }

                $listings[] = match (true) {
                    $result instanceof BlockDeltaResult && in_array((string) $block->ref, $result->listed, true) => $row($block, $campaignId, true, null),
                    // Not sent for now, and nothing said against it: QueueMissingTrafficBlocksAction sends it at the next turn of the sync.
                    $result instanceof BlockDeltaResult && in_array((string) $block->ref, $result->unasked, true) => $row($block, $campaignId, false, null),
                    $result instanceof BlockDeltaResult => $row($block, $campaignId, false, TrafficConnectorFailure::Rejected->value),
                    $block->listings->firstWhere('campaign_id', $campaignId)?->listed === true => $row($block, $campaignId, true, null),
                    default => $row($block, $campaignId, false, $result->failure->value),
                };
            }
        }

        foreach ($removing as $block) {
            foreach ($from[(int) $block->id] as $campaignId) {
                $result = $results[$campaignId];
                $listings[] = match (true) {
                    $result instanceof ConnectorException => $row($block, $campaignId, true, $result->failure->value),
                    in_array((string) $block->ref, $result->listed, true) => $row($block, $campaignId, true, TrafficConnectorFailure::Rejected->value),
                    default => $row($block, $campaignId, false, null),
                };
            }
        }

        $last = $results === [] ? null : $results[array_key_last($results)];
        $status = $last?->httpStatus;
        $done = count(array_filter($results, fn (BlockDeltaResult|ConnectorException $result): bool => $result instanceof BlockDeltaResult && $result->applied));
        // On a list before, sent with it again, and gone from it by the network's answer: said in the log, and shown by the next read.
        $dropped = array_unique(array_merge([], ...array_map(fn (BlockDeltaResult|ConnectorException $result): array => $result instanceof BlockDeltaResult ? $result->dropped : [], array_values($results))));

        // Where the blocks stand, their new states and the batch's line of the log, together: a log line that can't be written leaves the blocks waiting, to be sent again.
        DB::transaction(function () use ($connection, $group, $first, $pending, $removing, $targets, $marked, $to, $from, $listings, $status, $done, $calls, $waits, $dropped): void {
            // The source, then its blocks, in the order every writer of blocks locks them (LocksTrafficRecords): an unblock, a push or a read
            // of the lists waits for this batch, or this batch for it, and none of them can delete a block under the listings written here.
            $this->lockSource((int) $connection->source_id);
            // What the lists hold is kept for every block still there, whatever became of it meanwhile: an unblock takes it off the lists these say hold it.
            $asked = TrafficBlock::query()->whereKey($group->pluck('id')->all())->orderBy('id')->lockForUpdate()->pluck('request_version', 'id')
                ->mapWithKeys(fn (mixed $version, mixed $id): array => [(int) $id => (int) $version])->all();
            $kept = array_values(array_filter($listings, fn (array $listing): bool => isset($asked[$listing['block_id']])));
            // A block is settled only while it is the request this batch read: one unblocked and blocked again, or blocked and unblocked again,
            // while the network was being called is in the state the batch read it in all the same, and waits for a batch of its own.
            $owned = fn (TrafficBlock $block): bool => ($asked[(int) $block->id] ?? null) === $block->request_version;

            foreach (collect($kept)->groupBy(fn (array $listing): int => count($listing)) as $alike) {
                foreach ($alike->chunk(500) as $chunk) {
                    TrafficBlockListing::query()->upsert($chunk->values()->all(), ['block_id', 'campaign_id'], array_slice(array_keys($chunk->first()), 2));
                }
            }

            // A block sent to every campaign is no longer for one it wasn't sent to that doesn't hold it; one sent to those it was missing from
            // keeps where it stands on the others. Nothing is on its way anywhere once the batch is written: a campaign marked that ended
            // meanwhile, or a block unblocked since it was marked, is no longer waited for.
            $everywhere = $pending->filter(fn (TrafficBlock $block): bool => $marked[(int) $block->id] === [])->pluck('id')->all();

            if ($everywhere !== []) {
                TrafficBlockListing::query()->whereIn('block_id', $everywhere)->whereNotIn('campaign_id', $targets)->where('listed', false)->where('maybe_listed', false)->delete();
            }

            TrafficBlockListing::takeBackMarks(array_values($group->pluck('id')->map(fn (mixed $id): int => (int) $id)->diff($waits)->all()));

            $standing = TrafficBlockListing::query()->whereIn('block_id', $group->pluck('id')->all())->orderBy('campaign_id')->get()->groupBy('block_id');
            $outcomes = [];
            $updates = [];

            foreach ($pending as $block) {
                $listings = $standing->get($block->id, collect());
                $stands = BlockStanding::of($listings);
                // The batch is judged by what it sent: a block sent only where it was missing went all the way once those campaigns took it.
                $goesOn = in_array($block->id, $waits, true);
                $sent = ! $goesOn && ($marked[(int) $block->id] === [] || $to[(int) $block->id] === []) ? $stands : BlockStanding::of($listings->whereIn('campaign_id', $to[(int) $block->id]));
                $outcomes[] = match ($sent['state']) {
                    TrafficBlockNetworkState::Applied => 'blocked',
                    TrafficBlockNetworkState::Partial => 'partly blocked',
                    default => 'not blocked',
                };

                if ($owned($block) && ! $goesOn) {
                    $updates[TrafficBlockNetworkState::Pending->value][$stands['state']->value.'|'.$stands['error']][] = $block->id;
                }
            }

            $gone = [];

            foreach ($removing as $block) {
                $goesOn = in_array($block->id, $waits, true);
                $held = $standing->get($block->id, collect())->where('listed', true)->when($goesOn, fn (Collection $lists): Collection => $lists->whereIn('campaign_id', $from[(int) $block->id]));
                // Judged by the campaigns it was taken off, not those the batch called for another block.
                $off = $standing->get($block->id, collect())->where('listed', false)->whereIn('campaign_id', $from[(int) $block->id])->isNotEmpty();
                $outcomes[] = match (true) {
                    $held->isEmpty() => 'taken off',
                    $off => 'still on some lists',
                    default => 'still on the lists',
                };

                if ($goesOn) {
                    continue;
                }

                // Off every list, it is gone, whichever unblock asked for it: nothing was sent for it in between.
                if ($held->isEmpty()) {
                    $gone[] = $block->id;

                    continue;
                }

                if ($owned($block)) {
                    $stands = BlockStanding::of($standing->get($block->id, collect()), $block->method === TrafficBlockMethod::Panel);
                    $updates[TrafficBlockNetworkState::Removing->value][$stands['state']->value.'|'.$stands['error']][] = $block->id;
                }
            }

            // Each result is written only over the state it was read in: a block unblocked, or blocked again, while the network was being called keeps its new state for the next sync.
            if ($gone !== []) {
                TrafficBlock::query()->whereKey($gone)->where('network_state', TrafficBlockNetworkState::Removing)->delete();
            }

            foreach ($updates as $was => $byStanding) {
                foreach ($byStanding as $key => $ids) {
                    [$state, $error] = explode('|', $key, 2);
                    TrafficBlock::query()->whereKey($ids)->where('network_state', $was)->update(['network_state' => $state, 'network_error' => $error === '' ? null : $error]);
                }
            }

            // Blocks waiting only for campaigns archived before they went sent nothing: they are back where they stood, and no line of the log
            // says they were applied.
            if ($calls === [] && $removing->isEmpty() && $pending->every(fn (TrafficBlock $block): bool => $marked[(int) $block->id] !== [])) {
                return;
            }

            $whole = array_filter($outcomes, fn (string $outcome): bool => in_array($outcome, ['blocked', 'taken off'], true));
            $ok = count($whole) === count($outcomes) && $dropped === [];
            $mixed = array_count_values($outcomes);

            TrafficBlockEvent::query()->create([
                'source_id' => $connection->source_id,
                'kind' => $removing->isNotEmpty() && $pending->isEmpty() ? 'removed' : 'applied',
                'level' => $first->level,
                'ref' => $group->count() === 1 ? $first->ref : null,
                'ref_count' => $group->count(),
                'refs' => $group->pluck('ref')->take(200)->values()->all(),
                'campaign_id' => $first->campaign_id,
                'method' => TrafficBlockMethod::Api,
                'actor' => TrafficActor::NetworkApi,
                'ok' => $ok,
                'partial' => ! $ok && ($whole !== [] || in_array('partly blocked', $outcomes, true) || in_array('still on some lists', $outcomes, true)),
                'http_status' => $status,
                'note' => mb_substr($done.' of '.count($calls).' campaigns'.(count($mixed) > 1 ? ' · '.collect($mixed)->map(fn (int $count, string $outcome): string => $count.' '.$outcome)->implode(', ') : '')
                    .($waits !== [] ? ' · other campaigns’ turns are still to come' : '')
                    .($dropped !== [] ? ' · no longer on a list they were sent with again: '.implode(', ', $dropped) : ''), 0, 300),
                'occurred_at' => now(),
            ]);
        });
    }
}
