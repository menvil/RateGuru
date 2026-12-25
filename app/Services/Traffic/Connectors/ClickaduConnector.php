<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;

/**
 * Clickadu's API for advertisers, as the API page of its panel describes it
 * (https://adv.clickadu.com/api/swagger/clickadu/swagger-v2.json, and
 * swagger.json beside it for the first version). Called at ssp.clickadu.com:
 * the file names adv.clickadu.com first and says that one may turn away
 * whatever is no browser. The key goes as it is in the `Authorization`
 * header.
 *
 * Statistics take one grouping a call, so a day is read by campaign, then
 * each campaign that cost something by zone, the days counted in UTC because
 * they are asked for so. Campaigns are read from the list of the account's
 * own: asked for alone, one of another advertiser's — a number made up in a
 * click — is answered with 403, as a missing key is. A campaign's blocked
 * zones are replaced whole.
 *
 * Dollars: the file says so of every amount. Not documented, and guessed:
 * that a campaign on a test run costs what its zones do once the test's
 * expenses are added to them. Unverified until checked on the owner's key.
 */
final class ClickaduConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://ssp.clickadu.com';

    /** The statistics and the targeting lists are the first version's, used beside the second. */
    private const string FIRST = self::BASE.'/v1.0/api/client';

    /** The network's IDs are whole numbers of 32 bits. */
    private const int LAST_ID = 0x7FFFFFFF;

    /** Campaigns one call may name. */
    private const int CAMPAIGNS = 50;

    /** Rows of statistics asked for at a time, the most there is; an account allowed fewer is answered with ten. */
    private const int PAGE = 1_000;

    /** Pages a report may take before the answer is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** How often statistics being rebuilt are asked for again, five seconds apart. */
    private const int TRIES = 3;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $balance = $this->json($this->get($session, self::BASE.'/api/v2/client/balance/'));
        // The account is given no name; an answer without its balance is none of this API's.
        StrictAnswer::amount($balance['result']['advertiser']['balance'] ?? null);

        return new ConnectorAccount('Clickadu account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $campaigns = $this->numbers($campaignIds, self::LAST_ID);

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $costs = [];

        foreach ($this->statistics($session, $networkDay, ['groupBy[]' => 'campaign_id']) as $row) {
            $costs[StrictAnswer::id($row['campaignId'] ?? null)] = StrictAnswer::amount($row['spent'] ?? null);
        }

        // The panel's own view of a campaign by zone adds the test's expenses too.
        return SpendDayReport::campaignByCampaign($campaigns, $costs, fn (string $campaign): array => array_map(fn (array $row): array => [
            'site' => '',
            'zone' => StrictAnswer::id($row['zone'] ?? null),
            'amount' => StrictAnswer::amount($row['spent'] ?? null),
            // Said of the formats that are clicked, and then an impression is no visit.
            'clicks' => isset($row['clicks']) ? StrictAnswer::count($row['clicks']) : null,
            'impressions' => StrictAnswer::count($row['impressions'] ?? null),
        ], $this->statistics($session, $networkDay, ['groupBy[]' => 'zone', 'campaignId[]' => $campaign, 'withTestExpenses' => '1', 'orderBy' => 'zone_id'])));
    }

    /** Everything but the devices: a campaign may be one for phones by its operating systems alone. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        return array_values(array_map(function (array $campaign): NetworkCampaign {
            [$model, $bid] = $this->bid($campaign);
            $format = $campaign['directionDisplayName'] ?? $campaign['direction'] ?? null;
            $budget = $campaign['dailyAmount'] ?? null;

            return new NetworkCampaign(
                id: StrictAnswer::id($campaign['id']),
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: $this->countries($campaign['targeting'] ?? null),
                format: is_string($format) ? ucfirst($format) : null,
                bidModel: $model,
                bidMobile: $bid,
                bidDesktop: $bid,
                // Null is no limit.
                dailyBudget: TrafficMoney::stored(StrictAnswer::amount($budget ?? 0), 2),
            );
        }, $this->read($session, $campaignIds)));
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Zone];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        $campaign = $this->read($session, [$campaignId])[$campaignId] ?? throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        $targeting = $campaign['targeting'] ?? null;

        // Only what a campaign is narrowed by stands in its targeting; one without targeting at all is no campaign read whole.
        if (! is_array($targeting)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $listed = $targeting['zone'] ?? ['list' => [], 'isExcluded' => true];

        if (! is_array($listed['list'] ?? null) || ! is_bool($listed['isExcluded'] ?? null)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        // An empty list isn't applied, whichever it is; one of zones to allow is left alone.
        if ($listed['list'] !== [] && ! $listed['isExcluded']) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return new CampaignBlockList(array_values(array_map(StrictAnswer::id(...), $listed['list'])));
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // A zone that came with a click as anything but a number is none of the network's: sent, it would have the whole list refused.
        $add = $this->numbers($add, self::LAST_ID);

        if ($add === [] && $remove === []) {
            return [null, $list->refs];
        }

        // The body as it is, an empty list too, which clears it. A list that changed nothing is answered with 304: what was read back judges.
        return [$this->eachInTurn([fn (): Response => $this->call(fn (PendingRequest $client): Response => $client
            ->withHeaders(['Authorization' => (string) $session->get('api_key')])
            ->withBody((string) json_encode($this->rewritten($list, $add, $remove)), 'application/json')
            ->put(self::FIRST.'/campaigns/'.$campaignId.'/blocked/zone/'))]), null];
    }

    /**
     * Those of the account's campaigns there are among the IDs, whole, by
     * their ID: one that is archived, deleted or another advertiser's is
     * missing.
     *
     * @param  list<string>  $campaignIds
     * @return array<array-key, array<mixed>>
     *
     * @throws ConnectorException
     */
    private function read(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach (array_chunk($this->numbers($campaignIds, self::LAST_ID), self::CAMPAIGNS) as $ids) {
            $query = implode('&', ['full=true', 'limit='.self::CAMPAIGNS, ...array_map(fn (string $id): string => 'campaignId[]='.$id, $ids)]);

            foreach (StrictAnswer::rows($this->json($this->get($session, self::BASE.'/api/v2/campaigns/?'.$query))['result'] ?? null) as $campaign) {
                $campaigns[StrictAnswer::id($campaign['id'] ?? null)] = $campaign;
            }
        }

        return $campaigns;
    }

    /**
     * What the campaign bids, and what for: a thousand impressions or a
     * click. A campaign may bid apart for groups of countries — then it has
     * no one bid — or for a conversion, which is neither.
     *
     * @param  array<mixed>  $campaign
     * @return array{0: string|null, 1: string|null}
     */
    private function bid(array $campaign): array
    {
        $model = match ($campaign['rateModel'] ?? null) {
            'cpm', 'scpm' => 'cpm',
            'cpc', 'scpc' => 'click',
            default => null,
        };
        // One raised or lowered stands beside the one in force until the next hour.
        $rates = array_filter(StrictAnswer::rows($campaign['rates'] ?? []), fn (array $rate): bool => ($rate['isFutureRate'] ?? false) !== true);
        $bids = array_unique(array_map(fn (array $rate): string => TrafficMoney::stored(StrictAnswer::amount($rate['amount'] ?? null), 6), $rates));

        return $model === null || count($bids) !== 1 ? [null, null] : [$model, (string) reset($bids)];
    }

    /**
     * The countries a campaign is for, every one where its targeting names
     * none; not known for one that names those it is not for, nor where an
     * entry is no country.
     *
     * @return list<string>|null
     */
    private function countries(mixed $targeting): ?array
    {
        // Only what a campaign is narrowed by stands in its targeting.
        if (is_array($targeting) && ! array_key_exists('country', $targeting)) {
            return [];
        }

        $list = $targeting['country']['list'] ?? null;

        if (! is_array($list) || ($targeting['country']['isExcluded'] ?? null) !== false) {
            return null;
        }

        $countries = array_values(array_map(fn (mixed $country): string => is_string($country) ? strtoupper($country) : '', $list));

        return preg_grep('/\A[A-Z]{2}\z/', $countries, PREG_GREP_INVERT) === [] ? $countries : null;
    }

    /**
     * A day's statistics, every page of them.
     *
     * @param  array<string, string>  $asked
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function statistics(ConnectorSession $session, string $day, array $asked): array
    {
        $rows = [];

        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $result = $this->page($session, ['dateFrom' => $day, 'dateTill' => $day, 'timezone' => 'UTC', 'limit' => self::PAGE, 'page' => $page, ...$asked]);
            $rows = [...$rows, ...StrictAnswer::rows($result['items'] ?? null)];

            if ($page >= StrictAnswer::count($result['totalPages'] ?? null)) {
                return $rows;
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * A page of statistics. While they are rebuilt the network answers
     * `UpdatingState` in their place, to be asked again in a few seconds; and
     * the first question about a day can take it two minutes.
     *
     * @param  array<string, int|string>  $query
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function page(ConnectorSession $session, array $query): array
    {
        for ($try = 1; $try <= self::TRIES; $try++) {
            if ($try > 1) {
                Sleep::for(5)->seconds();
            }

            $result = $this->json($this->get($session, self::FIRST.'/statistics/?'.http_build_query($query), seconds: 120))['result'] ?? null;

            if ($result !== 'UpdatingState') {
                return is_array($result) ? $result : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::Unavailable);
    }

    private function get(ConnectorSession $session, string $address, int $seconds = 20): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client
            ->withHeaders(['Authorization' => (string) $session->get('api_key')])
            ->timeout($seconds)
            ->get($address));
    }

    /** Two calls a second, the least the network allows of any kind. How many an hour — 200, an older help page says — is up to how often it is asked. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
