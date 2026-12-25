<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Enums\TrafficDevice;
use App\Support\Traffic\Money\TrafficMoney;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;

/**
 * TrafficJunky's API, in the two versions it runs side by side, a token for
 * both: what a campaign cost from the first
 * (https://api.trafficjunky.com/docs/api-docs.json, `campaigns/bids/stats`),
 * which adds up the days asked for, so each day is asked for alone; what a
 * campaign is from the second (docs/v2/api-v2-docs.json). Neither says what a
 * site or a spot cost. Amounts are US dollars, as the second says of each.
 *
 * Nothing is blocked: a campaign has no list of what it blocks, only the
 * sources it buys (`sources`), one to allow. Its bid is a price for each
 * source and country, no one figure, and is left to be typed in.
 *
 * Not documented: whether the rows of a report come as a list, under their
 * campaigns' IDs or, for one campaign, by themselves — each is read — and the time zone of its days, taken for
 * Eastern, in which TrafficJunky schedules campaigns. Unverified until
 * checked on the owner's token.
 */
final class TrafficJunkyConnector implements ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;

    private const string BASE = 'https://api.trafficjunky.com/api';

    /** Rows asked for at a time, the most the API's second version gives. */
    private const int PAGE = 100;

    /** Pages a list may take before it is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** The campaigns the API lists, a type a call (`GET /v2/campaigns`: `type`). */
    private const array TYPES = ['bid', 'deal'];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $member = $this->read($session, '/member.json');
        // A token the second version refuses is told now, not by a turn that fails.
        $this->listed($session, '/v2/campaigns', ['type' => self::TYPES[0]]);

        return new ConnectorAccount((string) ($member['username'] ?? 'TrafficJunky account'), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        $rows = [];

        do {
            $read = count($rows);
            $page = $this->spendPage($session, $networkDay, $read);

            // Its rows are counted from 1, so a page asked for from the last row read holds it: one that doesn't counts them another way, and would leave some out.
            if ($read > 0 && ! isset($page[array_key_last($rows)])) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $rows += $page;

            // A full page with nothing new in it is the one before given again: what comes after it is missing.
            if ($read > 0 && count($page) === self::PAGE && count($rows) === $read) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        } while (count($page) === self::PAGE);

        return new SpendDayReport(array_values(array_intersect_key($rows, array_flip($campaignIds))), true);
    }

    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Bid]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $formats = array_column($this->listed($session, '/v2/ad-formats'), 'text', 'id');
        $platforms = array_column($this->listed($session, '/v2/platforms'), 'key', 'id');
        $campaigns = [];

        // Listed rather than asked for one by one: the file answers an ID the account doesn't have — deleted there, a typo, a forged click — with a 403, as a refused token.
        foreach (self::TYPES as $type) {
            foreach ($this->listed($session, '/v2/campaigns', ['type' => $type]) as $campaign) {
                $id = StrictAnswer::id($campaign['id'] ?? null);

                if (! in_array($id, $campaignIds, true)) {
                    continue;
                }

                $campaigns[] = new NetworkCampaign(
                    id: $id,
                    name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                    countries: $this->countriesOf($campaign),
                    devices: $this->devicesOn($platforms[$campaign['platform_id'] ?? 0] ?? null),
                    format: $formats[$campaign['ad_format_id'] ?? 0] ?? null,
                    dailyBudget: isset($campaign['daily_budget']) ? TrafficMoney::stored(StrictAnswer::amount($campaign['daily_budget']), 2) : null,
                );
            }
        }

        return $campaigns;
    }

    /**
     * A page of what each campaign cost on a day, by the campaign's ID, from
     * the last row read on.
     *
     * @return array<array-key, array{campaign: string, site: string, zone: string, amount: string, clicks: int, impressions: int}>
     *
     * @throws ConnectorException
     */
    private function spendPage(ConnectorSession $session, string $networkDay, int $read): array
    {
        $day = CarbonImmutable::parse($networkDay)->format('d/m/Y');
        $answer = $this->read($session, '/campaigns/bids/stats.json', [
            'startDate' => $day, 'endDate' => $day, 'limit' => self::PAGE, ...($read === 0 ? [] : ['offset' => $read]),
        ]);
        // One campaign may come by itself, as the file draws the answer.
        $answer = StrictAnswer::rows(isset($answer['campaignId']) ? [$answer] : $answer);
        $rows = [];

        foreach ($answer as $row) {
            $id = StrictAnswer::id($row['campaignId'] ?? null);
            $impressions = $row['impressions'] ?? null;
            $rows[$id] = [
                'campaign' => $id,
                'site' => '',
                'zone' => '',
                'amount' => StrictAnswer::amount($row['cost'] ?? null),
                'clicks' => StrictAnswer::count($row['clicks'] ?? null),
                // The one figure the API gives as text, its thousands maybe set apart.
                'impressions' => StrictAnswer::count(is_string($impressions) ? str_replace(',', '', $impressions) : $impressions),
            ];
        }

        // Two rows of one campaign would be parts of what it cost.
        return count($rows) === count($answer) ? $rows : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * The countries a campaign is sent to, one narrowed to a region or a city
     * by its country; nothing for a targeting that can't be read.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>|null
     */
    private function countriesOf(array $campaign): ?array
    {
        $places = $campaign['targetings']['geo']['include'] ?? null;
        $countries = is_array($places) ? array_map(fn (mixed $place): string => strtoupper((string) ($place['country'] ?? '')), $places) : [];

        return $countries === [] || in_array('', $countries, true) ? null : array_values(array_unique($countries));
    }

    /** @return list<string>|null the devices of a platform (`GET /v2/platforms`), none named for every one */
    private function devicesOn(?string $platform): ?array
    {
        $device = TrafficDevice::tryFrom((string) $platform);

        return $platform === 'all' ? [] : ($device === null ? null : [$device->value]);
    }

    /**
     * Every entry of a list of the API's second version, page after page
     * where it says there are more; one that isn't given in pages is asked
     * for once.
     *
     * @param  array<string, string>  $query
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function listed(ConnectorSession $session, string $path, array $query = []): array
    {
        if ($query === []) {
            return StrictAnswer::rows($this->read($session, $path)['data'] ?? null);
        }

        $entries = [];

        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $answer = $this->read($session, $path, [...$query, 'per_page' => self::PAGE, 'page' => $page]);
            $found = StrictAnswer::rows($answer['data'] ?? null);
            $entries = [...$entries, ...$found];

            if ($found === [] || ($answer['meta']['has_more'] ?? false) !== true) {
                return $entries;
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function read(ConnectorSession $session, string $path, array $query = []): array
    {
        return $this->json($this->call(fn (PendingRequest $client) => $client->withToken((string) $session->get('api_token'))->get(self::BASE.$path, $query)));
    }

    /** There is a limit (429), but not which: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
