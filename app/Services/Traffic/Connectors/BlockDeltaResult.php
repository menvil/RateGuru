<?php

namespace App\Services\Traffic\Connectors;

/**
 * What a campaign's block list became after a change: whether it holds every
 * site or zone added and none removed, and the list itself, by which each of
 * them is judged on its own.
 */
final readonly class BlockDeltaResult
{
    /**
     * @param  list<string>  $listed  the list as the network has it now
     * @param  list<string>  $dropped  what was sent with a list written whole, was on it before, and is on it no longer by the network's answer
     * @param  list<string>  $unasked  what wasn't sent, the network not asked yet whether it can have it on a list: for a later turn
     */
    public function __construct(public bool $applied, public ?int $httpStatus, public array $listed, public array $dropped = [], public array $unasked = []) {}
}
