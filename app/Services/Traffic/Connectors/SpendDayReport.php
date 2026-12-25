<?php

namespace App\Services\Traffic\Connectors;

use App\Support\Traffic\Money\TrafficMoney;

/**
 * A network's spend for one of its days, by campaign, site and zone where it
 * says — and whether the figures were complete: a day is closed only once
 * its figures came whole.
 */
final readonly class SpendDayReport
{
    /** @param  list<array{campaign: string, site: string, zone: string, amount: string, clicks: int|null, impressions: int|null}>  $rows */
    public function __construct(public array $rows, public bool $complete, public bool $told = true) {}

    /** A day the network no longer reports: nothing is said of it, and the figures it gave before stand. */
    public static function outOfReach(): self
    {
        return new self([], false, told: false);
    }

    /**
     * The day of a network whose report takes one breakdown a call: read by
     * campaign first, then each campaign that cost something by site or
     * zone, in a call of its own. What a campaign cost beyond its rows is kept
     * as the campaign's own, named for no place, so none of it is ever lost;
     * the day is complete only once they add up.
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
            $short = TrafficMoney::of($costs[$id] ?? 0);

            if ($short->isZero()) {
                continue;
            }

            foreach ($byPlace($id) as $row) {
                $rows[] = ['campaign' => $id, ...$row];
                $short = $short->minus(TrafficMoney::of($row['amount']));
            }

            // Less than a cent is the network's rounding of its rows; a whole one is a row missing.
            if ($short->abs()->isLessThan('0.01')) {
                continue;
            }

            $complete = false;

            if ($short->isPositive()) {
                $rows[] = ['campaign' => $id, 'site' => '', 'zone' => '', 'amount' => TrafficMoney::stored($short), 'clicks' => null, 'impressions' => null];
            }
        }

        return new self($rows, $complete);
    }
}
