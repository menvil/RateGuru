<?php

namespace App\Services\Traffic\Connectors;

/**
 * A campaign's block list as its network has it: the sites or zones it
 * blocks, and what a change of it is written from — the entries as the
 * network gave them, or which list it is, where a campaign points to one it
 * may share. Where the network says a site is blocked only beside the site's
 * statistics, `named` is every one its answer speaks of, blocked or not: of
 * any other it says neither.
 */
final readonly class CampaignBlockList
{
    /**
     * @param  list<string>  $refs
     * @param  list<string>|null  $named  null where the answer is the whole list
     */
    public function __construct(public array $refs, public mixed $from = null, public ?array $named = null) {}

    /** Whether the network's answer leaves unsaid if the site or zone is blocked. */
    public function leavesOpen(string $ref): bool
    {
        return $this->named !== null && ! in_array($ref, $this->named, true);
    }
}
