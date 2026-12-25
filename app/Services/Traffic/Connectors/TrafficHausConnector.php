<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;

/**
 * TrafficHaus' statistics for advertisers (https://admin.traffichaus.com/api.php,
 * "Advertiser Stats"): what a campaign cost over the days asked for, no site,
 * zone or country said. Nothing else of its API is of use here: no call reads
 * a campaign or knows of blocked sites. The key is a parameter of the address,
 * and an error comes with a 200. Its panel counts in dollars, so an account
 * is one in dollars, and its days in Pacific time (its help for advertisers).
 *
 * The fields of a row are not documented. Asked for one campaign and one day
 * at a time, a row needn't say whose it is, and one name is left to guess:
 * `cost`, the word TrafficHaus' own panel has for it. A row without it fails
 * the read — already when the key is typed in, which reads the account's last
 * month. Unverified until checked on the owner's key.
 */
final class TrafficHausConnector implements ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;

    private const string REPORT = 'https://admin.traffichaus.com/api/v1/advertiser_stats.php';

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $today = CarbonImmutable::now(ConnectorDescription::of(TrafficConnector::TrafficHaus)->reportsIn);
        $this->costs($session, $today->subDays(30)->toDateString(), $today->toDateString());

        return new ConnectorAccount('TrafficHaus account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $rows = [];

        // An ID that is no number, or several in one, names no campaign of the network.
        foreach (array_filter($campaignIds, 'ctype_digit') as $id) {
            $costs = $this->costs($session, $networkDay, $networkDay, $id);

            if (count($costs) > 1) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            foreach ($costs as $cost) {
                $rows[] = ['campaign' => $id, 'site' => '', 'zone' => '', 'amount' => $cost, 'clicks' => null, 'impressions' => null];
            }
        }

        return new SpendDayReport($rows, true);
    }

    /**
     * What each campaign cost from one day to another, both counted — every
     * one of the account's, or the one asked for.
     *
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function costs(ConnectorSession $session, string $from, string $to, ?string $campaignId = null): array
    {
        $answer = $this->json($this->call(fn (PendingRequest $client) => $client->get(self::REPORT, [
            'api_key' => (string) $session->get('api_key'),
            'start_date' => $from,
            'end_date' => $to,
            ...($campaignId === null ? [] : ['campaigns' => $campaignId]),
            'group_by' => 'campaign',
            // The rows as they are, with nothing around them.
            'format' => 0,
        ])));

        // {"status":{"code":"error","message":"Permission Denied"}} is how it answers without a key.
        if (($answer['status']['code'] ?? null) === 'error') {
            throw new ConnectorException(($answer['status']['message'] ?? null) === 'Permission Denied' ? TrafficConnectorFailure::Auth : TrafficConnectorFailure::Rejected);
        }

        return array_map(fn (array $row): string => StrictAnswer::amount($row['cost'] ?? null), StrictAnswer::rows($answer));
    }

    /** No limit is documented: four calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 250;
    }
}
