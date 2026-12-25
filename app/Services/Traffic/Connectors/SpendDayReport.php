<?php

namespace App\Services\Traffic\Connectors;

/**
 * A network's spend for one of its days, by campaign, site and zone where it
 * says — and whether the figures were complete: a day is closed only once
 * its figures came whole.
 */
final readonly class SpendDayReport
{
    /** @param  list<array{campaign: string, site: string, zone: string, amount: string, clicks: int|null, impressions: int|null}>  $rows */
    public function __construct(public array $rows, public bool $complete) {}

    /**
     * The day of a network whose report takes one breakdown a call: read by
     * campaign first, then each campaign that cost something by site or
     * zone, in a call of its own — and complete only once every campaign's
     * rows add up to what the day says it cost.
     *
     * @param  list<string>  $campaignIds  the network's IDs of the campaigns RateGuru saw clicks of
     * @param  array<array-key, string>  $costs  what each campaign cost that day, by its ID
     * @param  callable(string): list<array{site: string, zone: string, amount: string, clicks: int|null, impressions: int|null}>  $byPlace  a campaign's day by site or zone
     *
     * @throws ConnectorException
     */
    public static function campaignByCampaign(array $campaignIds, array $costs, callable $byPlace): self
    {
        $rows = [];
        $complete = true;

        foreach ($campaignIds as $id) {
            $cost = (float) ($costs[$id] ?? 0);

            if ($cost === 0.0) {
                continue;
            }

            $sum = 0.0;

            foreach ($byPlace($id) as $row) {
                $rows[] = ['campaign' => $id, ...$row];
                $sum += (float) $row['amount'];
            }

            $complete = $complete && abs($cost - $sum) < 0.01;
        }

        return new self($rows, $complete);
    }
}
