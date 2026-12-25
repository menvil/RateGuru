<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use Illuminate\Http\Client\PendingRequest;

/**
 * JuicyAds' API (https://api.juicyads.com/docs/v1.txt), which knows popunder
 * campaigns alone and only reads: the account's campaigns in one list, and
 * what one of them cost by day, or by site over the days asked for. A day is
 * read campaign by campaign, its sites held to what the day says it cost. The
 * key is part of the address. JuicyAds charges in US dollars (its terms), so
 * an account is one in dollars.
 *
 * A campaign's `amount` and `daily_max` are given without saying what they
 * are, and are left to be typed in; its devices aren't given.
 *
 * Not documented: how several accepted countries are written, taken for codes
 * between commas, none of them being every country; and the time zone of a
 * day, taken for the US Eastern one JuicyAds says its servers run on.
 * Unverified until checked on the owner's key.
 */
final class JuicyAdsConnector implements ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;

    private const string BASE = 'https://api.juicyads.com';

    /** @var array<array-key, array<mixed>>|null the account's popunder campaigns by ID, read once a turn */
    private ?array $popunders = null;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $this->popunders($session);

        return new ConnectorAccount('JuicyAds account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        // A banner campaign, or one made up in a click, isn't the API's to report: asked for, it is a page not found.
        $popunders = $this->popunders($session);
        $campaigns = array_values(array_filter($campaignIds, fn (string $id): bool => isset($popunders[$id])));
        $costs = [];

        foreach ($campaigns as $id) {
            $days = $this->statistics($session, $id, $networkDay);

            if (count($days) > 1 || ($days !== [] && ($days[0]['thedate'] ?? null) !== $networkDay)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $costs[$id] = $days === [] ? '0' : StrictAnswer::amount($days[0]['spend'] ?? null);
        }

        return SpendDayReport::campaignByCampaign($campaigns, $costs, fn (string $id): array => array_map(fn (array $row): array => [
            'site' => StrictAnswer::id($row['site_id'] ?? null),
            'zone' => '',
            'amount' => StrictAnswer::amount($row['spend'] ?? null),
            // A popunder is a visit, and has no clicks to count.
            'clicks' => null,
            'impressions' => StrictAnswer::count($row['imps'] ?? null),
        ], $this->statistics($session, $id, $networkDay, '/site')));
    }

    public function campaignDetails(): array
    {
        return [TrafficCampaignDetail::Name, TrafficCampaignDetail::Format, TrafficCampaignDetail::Countries];
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach ($campaignIds === [] ? [] : $this->popunders($session) as $id => $campaign) {
            if (in_array((string) $id, $campaignIds, true)) {
                $campaigns[] = new NetworkCampaign(
                    id: (string) $id,
                    name: isset($campaign['campaign_name']) ? (string) $campaign['campaign_name'] : null,
                    countries: $this->countriesOf($campaign),
                    format: 'Popunder',
                );
            }
        }

        return $campaigns;
    }

    /**
     * The countries a campaign accepts, every one where it names none;
     * nothing for a list that isn't of two-letter codes.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>|null
     */
    private function countriesOf(array $campaign): ?array
    {
        if (! array_key_exists('accepted_countries', $campaign)) {
            return null;
        }

        $countries = array_values(array_filter(array_map(trim(...), explode(',', strtoupper((string) $campaign['accepted_countries'])))));

        return array_filter($countries, fn (string $country): bool => preg_match('/\A[A-Z]{2}\z/', $country) !== 1) === [] ? $countries : null;
    }

    /**
     * @return array<array-key, array<mixed>>
     *
     * @throws ConnectorException
     */
    private function popunders(ConnectorSession $session): array
    {
        if ($this->popunders === null) {
            $campaigns = $this->read($session, '/campaigns/popunders/{token}');
            $this->popunders = array_combine(array_map(fn (array $campaign): string => StrictAnswer::id($campaign['id'] ?? null), $campaigns), $campaigns);
        }

        return $this->popunders;
    }

    /**
     * A campaign's figures for one day, by day or by site.
     *
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function statistics(ConnectorSession $session, string $campaignId, string $networkDay, string $by = ''): array
    {
        return $this->read($session, '/statistics/popunders/advertiser/{token}/'.rawurlencode($campaignId).'/'.$networkDay.'/'.$networkDay.$by);
    }

    /**
     * @param  string  $path  as the documentation writes it, the key in place of its {token}
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function read(ConnectorSession $session, string $path): array
    {
        $address = self::BASE.str_replace('{token}', rawurlencode((string) $session->get('api_key')), $path);

        return StrictAnswer::rows($this->json($this->call(fn (PendingRequest $client) => $client->get($address))));
    }

    /** No limit is documented: four calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 250;
    }
}
