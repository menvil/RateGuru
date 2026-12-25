<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficConnectorFailure;
use Illuminate\Http\Client\Response;

/**
 * Reading and changing campaigns' block lists, whichever way a network keeps
 * them: a connector says how to read one campaign's list and how to write a
 * change of it, and the change itself is one for all — read first, only what
 * is missing put on and only what is there taken off, judged by the list
 * read back. Networks keep them in three ways:
 *
 * - replaced whole: write rewritten(), the list read with the change in it;
 * - changed an entry at a time: send them through eachInTurn(); or several
 *   in a call it takes whole or not at all: through byHalvesWhereRefused();
 * - kept in a list of its own that a campaign points to, shared or not:
 *   campaignBlockList() follows the campaign to its list and gives back which
 *   it is (CampaignBlockList::$from), changeBlockList() writes to that one, in
 *   either of the ways above.
 *
 * One that tells of an entry only beside its statistics says which it spoke
 * of (CampaignBlockList::$named): an entry it left unsaid is put on or taken
 * off all the same, and changeBlockList() answers for it by what the network
 * said to the call.
 */
trait KeepsCampaignBlockLists
{
    /**
     * A campaign's list at a level, never written: `Unsupported` for a
     * campaign that lists what to allow, `UnexpectedResponse` for an answer
     * without its list — never taken for an empty one.
     *
     * @throws ConnectorException
     */
    abstract private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList;

    /**
     * Writes a change of the list read: what to put on it, none of it there,
     * and what to take off it, all of it there, as far as the network said.
     *
     * @param  list<string>  $add
     * @param  list<string>  $remove
     * @return array{0: int|null, 1: list<string>|null} the answer's HTTP status, and the list as it now is where the network answered with it
     *
     * @throws ConnectorException
     */
    abstract private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array;

    public function blockLists(ConnectorSession $session, array $campaignIds, TrafficBlockLevel $level): BlockListsRead
    {
        $this->refuseOtherLevels($level);
        $lists = [];
        $named = [];
        $failure = null;

        foreach ($campaignIds as $id) {
            // A campaign the network doesn't know, or one listing what to allow, has no list of what it blocks.
            try {
                $list = $this->campaignBlockList($session, $id, $level);
                $lists[$id] = array_values(array_unique($list->refs));

                if ($list->named !== null) {
                    $named[$id] = $list->named;
                }
            } catch (ConnectorException $exception) {
                if ($exception->failure === TrafficConnectorFailure::Unsupported || $this->unknownCampaign($exception)) {
                    continue;
                }

                if ($exception->failure->needsAttention()) {
                    throw $exception->forCampaign($id);
                }

                // The sync says whose list it couldn't read; the other campaigns' are read all the same, unless the network is down, slow or busy.
                $failure ??= $exception->forCampaign($id);

                if ($exception->failure->passes()) {
                    break;
                }
            }
        }

        return new BlockListsRead($lists, $failure, $named);
    }

    public function applyBlockDelta(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, array $add, array $remove): BlockDeltaResult
    {
        $this->refuseOtherLevels($level);
        $list = $this->campaignBlockList($session, $campaignId, $level);
        $missing = array_values(array_diff(array_unique($add), $list->refs));
        $there = array_values(array_filter(array_unique($remove), fn (string $ref): bool => in_array($ref, $list->refs, true) || $list->leavesOpen($ref)));
        [$status, $listed] = $missing === [] && $there === [] ? [null, $list->refs] : $this->changeBlockList($session, $campaignId, $level, $list, $missing, $there);
        // An answer without the list proves nothing: it is read back, never taken to be the one sent.
        $listed ??= $this->campaignBlockList($session, $campaignId, $level)->refs;

        return new BlockDeltaResult(array_diff($add, $listed) === [] && array_intersect($remove, $listed) === [], $status, $listed);
    }

    /**
     * The list with the change in it, for a network that replaces it whole.
     *
     * @param  list<string>  $add
     * @param  list<string>  $remove
     * @return list<string>
     *
     * @throws ConnectorException when it would hold more than the network takes
     */
    private function rewritten(CampaignBlockList $list, array $add, array $remove, ?int $most = null): array
    {
        $refs = array_values(array_diff(array_unique([...$list->refs, ...$add]), $remove));

        return $most === null || count($refs) <= $most ? $refs : throw new ConnectorException(TrafficConnectorFailure::LimitReached);
    }

    /**
     * Makes a change's calls one after another, for a network that takes it
     * an entry at a time or adds and removes apart. One it refuses — a site
     * it doesn't know — costs the others nothing: the list read back says
     * which went. A network slow, down or busy, or a refused key, stops it.
     *
     * @param  iterable<callable(): Response>  $calls
     * @return int|null the last answer's HTTP status
     *
     * @throws ConnectorException
     */
    private function eachInTurn(iterable $calls): ?int
    {
        $status = null;

        foreach ($calls as $call) {
            try {
                $status = $call()->status();
            } catch (ConnectorException $exception) {
                if ($exception->failure !== TrafficConnectorFailure::Rejected) {
                    throw $exception;
                }

                $status = $exception->httpStatus;
            }
        }

        return $status;
    }

    /**
     * Sends entries in as few calls as the network takes them in. Ones it
     * refuses together are sent again by halves, for a network that takes
     * all of a call or nothing: one it doesn't know — a site made up in a
     * click — ends up alone, and costs the others nothing.
     *
     * @param  list<string>  $refs
     * @param  callable(non-empty-list<string>): Response  $send
     * @param  int<1, max>  $most  how many of them a call takes
     * @return int|null the last answer's HTTP status
     *
     * @throws ConnectorException
     */
    private function byHalvesWhereRefused(array $refs, callable $send, int $most): ?int
    {
        $status = null;

        foreach (array_chunk($refs, $most) as $some) {
            try {
                $status = $send($some)->status();
            } catch (ConnectorException $exception) {
                if ($exception->failure !== TrafficConnectorFailure::Rejected) {
                    throw $exception;
                }

                $status = count($some) === 1 ? $exception->httpStatus : $this->byHalvesWhereRefused($some, $send, max(1, intdiv(count($some) + 1, 2)));
            }
        }

        return $status;
    }

    /** Whether a call failed because the network doesn't know the campaign — deleted there, a typo, a forged click. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->httpStatus === 404;
    }

    /** @throws ConnectorException */
    private function refuseOtherLevels(TrafficBlockLevel $level): void
    {
        if (! in_array($level, $this->blockLevels(), true)) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }
    }
}
