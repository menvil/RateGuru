<?php

namespace App\Services\Traffic\Connectors;

/**
 * What a read of campaigns' block lists at one level brought back: each list
 * read, by the campaign's ID with the network, and why the first list that
 * couldn't be read wasn't, naming its campaign. A list that couldn't be read
 * is left out, never taken for an empty one. For a network that speaks only
 * of some sites (CampaignBlockList::$named), those it named of each campaign:
 * a site it didn't name wasn't said to be off the list.
 */
final readonly class BlockListsRead
{
    /**
     * @param  array<string, list<string>>  $lists
     * @param  array<string, list<string>>  $named  none for a campaign whose list was read whole
     * @param  list<string>  $called  the campaigns the network was called about, whatever it answered: those after one that stopped the reading weren't
     */
    public function __construct(public array $lists, public ?ConnectorException $failure = null, public array $named = [], public array $called = []) {}
}
