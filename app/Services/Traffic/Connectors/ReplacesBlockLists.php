<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;

/**
 * Changes campaigns' block lists on a network that takes one only whole and
 * can't be asked for it just before: what goes is the list as RateGuru knows
 * it, with the change in it (ReplaceCampaignBlockListAction). One that shows
 * its lists, if only now and then, is a ReadsBlockLists too; one that shows
 * them to no call is not, and is written on the administrator's word alone.
 */
interface ReplacesBlockLists
{
    /** @return list<TrafficBlockLevel> what the network's API can block */
    public function blockLevels(): array;

    /**
     * Those of the sites or zones the network can have on a list: one made up
     * in a click is never sent, and costs the others nothing. And those it
     * wasn't asked of, a turn taking only so many calls: for a later one.
     *
     * @param  list<string>  $refs
     * @return array{0: list<string>, 1: list<string>}
     *
     * @throws ConnectorException
     */
    public function listable(ConnectorSession $session, TrafficBlockLevel $level, array $refs): array;

    /**
     * Makes the campaign's list this one, a list to block, whatever it was:
     * all of it or nothing.
     *
     * @param  list<string>  $refs  the whole of it, each listable; none empties it
     * @return array{0: int|null, 1: list<string>} the answer's HTTP status, and what the list now holds: as the answer says, or, where it says nothing, what was sent
     *
     * @throws ConnectorException
     */
    public function replaceBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, array $refs): array;
}
