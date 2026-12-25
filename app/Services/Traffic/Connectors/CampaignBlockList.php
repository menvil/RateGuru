<?php

namespace App\Services\Traffic\Connectors;

/**
 * A campaign's block list as its network has it: the sites or zones it
 * blocks, and what a change of it is written from — the entries as the
 * network gave them, or which list it is, where a campaign points to one it
 * may share.
 */
final readonly class CampaignBlockList
{
    /** @param  list<string>  $refs */
    public function __construct(public array $refs, public mixed $from = null) {}
}
