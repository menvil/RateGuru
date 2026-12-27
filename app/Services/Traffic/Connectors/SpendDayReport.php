<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Brick\Math\BigDecimal;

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
     * The day of a network whose one report has every campaign of the
     * account, held to its own total and kept for the campaigns asked about.
     * Rows without a total, or a total of rows that didn't come, are no
     * report read whole: refused, so the day's figures stand.
     *
     * @param  list<array{campaign: string, site: string, zone: string, amount: string, clicks: int|null, impressions: int|null}>  $rows
     * @param  mixed  $total  as the answer gives it
     * @param  list<string>  $campaignIds
     *
     * @throws ConnectorException
     */
    public static function ofAccount(array $rows, mixed $total, array $campaignIds, string $rounding = '0'): self
    {
        $said = $total === null && $rows === [] ? TrafficMoney::stored(0) : StrictAnswer::amount($total);

        if ($rows === [] && TrafficMoney::of($said)->isPositive()) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return new self(
            array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaignIds, true))),
            self::addsUp($rows, $said, $rounding),
        );
    }

    /**
     * The day of a network that gives both at once, every campaign's places
     * and what each campaign cost. Places that cost something, on a campaign
     * the other report says cost nothing or doesn't speak of, contradict it.
     *
     * @param  list<string>  $campaignIds
     * @param  array<array-key, string>  $costs  what each campaign cost, by its ID
     * @param  array<array-key, list<array{site: string, zone: string, amount: string, clicks: int|null, impressions: int|null}>>  $places  by campaign
     *
     * @throws ConnectorException
     */
    public static function ofTwoReports(array $campaignIds, array $costs, array $places): self
    {
        foreach ($places as $id => $rows) {
            if (TrafficMoney::of($costs[$id] ?? 0)->isZero() && array_any($rows, fn (array $row): bool => TrafficMoney::of($row['amount'])->isPositive())) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        return self::campaignByCampaign($campaignIds, $costs, fn (string $id): array => $places[$id] ?? []);
    }

    /**
     * Whether rows add up to the total the network gives of them: less than a
     * cent apart is its rounding, a whole one a row missing.
     *
     * @param  list<array{amount: string, ...}>  $rows
     * @param  string  $rounding  what the network's rounding of each row may add to that
     */
    public static function addsUp(array $rows, string $total, string $rounding = '0'): bool
    {
        $short = array_reduce($rows, fn (BigDecimal $left, array $row): BigDecimal => $left->minus(TrafficMoney::of($row['amount'])), TrafficMoney::of($total));

        return $short->abs()->isLessThan(TrafficMoney::of($rounding)->multipliedBy(count($rows))->plus('0.01'));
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
