<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficConnectorFailure;

/**
 * Reading campaigns' block lists: a connector says how to read one
 * campaign's, and one that can't be read costs the others nothing.
 */
trait ReadsCampaignBlockLists
{
    /**
     * A campaign's list at a level, never written: `Unsupported` for a
     * campaign that lists what to allow, `UnexpectedResponse` for an answer
     * without its list — never taken for an empty one.
     *
     * @throws ConnectorException
     */
    abstract private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList;

    public function blockLists(ConnectorSession $session, array $campaignIds, TrafficBlockLevel $level): BlockListsRead
    {
        $this->refuseOtherLevels($level);
        $lists = [];
        $named = [];
        $called = [];
        $failure = null;

        foreach ($campaignIds as $id) {
            $called[] = $id;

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

        return new BlockListsRead($lists, $failure, $named, $called);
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
