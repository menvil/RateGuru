<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * The API of ClickAdilla, which Onclicka runs on too. Its file (OpenAPI
 * 2.7.1), shown in the panel to those signed in, names ClickAdilla's address
 * alone: that Onclicka's answers the same at its own is inferred, both panels
 * being one script on the same servers. Statistics take one breakdown a call:
 * a day is read by campaign, then each campaign that cost something by site,
 * which is its domain, as `[DOMAIN]` in the link is.
 *
 * Nothing is blocked. The one call for it sets the spots a campaign allows or
 * blocks, not saying whether it adds to those set before or takes their
 * place, and no answer shows them: a list to allow would be overwritten
 * unseen. For sites there is no call at all.
 *
 * Costs are in dollars by the file, prices and limits by the help, which has
 * the days in UTC. Not documented: whether the last day asked for is counted
 * in, and how often the API may be called. Unverified until checked on the
 * owner's keys.
 */
final class ClickAdillaConnector implements ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;

    /** Pages of campaigns, fifteen on each, before the list is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** What a campaign shows, by its `ad_format`. */
    private const array FORMATS = [
        'popunder' => 'Popunder', 'in-page-ad' => 'In-page push', 'web-push' => 'Push', 'banner' => 'Banner', 'native-ad' => 'Native', 'in-stream-ad' => 'Video',
        'direct-link' => 'Tab-direct link', 'interstitial' => 'Interstitial', 'gallery' => 'Gallery', 'ios-calendar' => 'iOS calendar',
    ];

    /** What a campaign's `price` is for, by its `pricing_model`: a thousand impressions, or a click. */
    private const array BID_MODELS = ['cpm' => 'cpm', 'cpc' => 'click'];

    /** @param  string  $base  the network's API, without a slash at its end */
    public function __construct(private readonly string $base) {}

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        return new ConnectorAccount(StrictAnswer::id($this->json($this->get($session, '/profile'))['data']['email'] ?? null), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $campaigns = $this->numbers($campaignIds);

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $costs = [];

        // Every campaign's: one made up in a click, asked for by its ID, might get the day refused.
        foreach ($this->statistics($session, $networkDay, ['group' => 'campaign']) as $row) {
            $costs[StrictAnswer::id($row['campaign_id'] ?? null)] = StrictAnswer::amount($row['cost'] ?? null);
        }

        return SpendDayReport::campaignByCampaign($campaigns, $costs, fn (string $id): array => array_map(fn (array $row): array => [
            'site' => StrictAnswer::place($row, 'site'),
            'zone' => '',
            'amount' => StrictAnswer::amount($row['cost'] ?? null),
            'clicks' => StrictAnswer::count($row['clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['impressions'] ?? null),
        ], $this->statistics($session, $networkDay, ['group' => 'site', 'campaigns' => [$id]])));
    }

    /** Everything but where it is shown: what a campaign is targeted by is sent to the API, never told by it. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Countries, TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $wanted = array_flip($this->numbers($campaignIds));
        $campaigns = [];

        for ($page = 1; $wanted !== []; $page++) {
            $answer = $this->json($this->outsideTheReport(fn (): Response => $this->get($session, '/campaigns', ['page' => $page])));

            foreach (StrictAnswer::rows($answer['data'] ?? null) as $campaign) {
                $id = StrictAnswer::id($campaign['id'] ?? null);

                if (! isset($wanted[$id])) {
                    continue;
                }

                unset($wanted[$id]);
                $bidModel = isset($campaign['price']) ? self::BID_MODELS[$campaign['pricing_model'] ?? ''] ?? null : null;
                $bid = $bidModel === null ? null : TrafficMoney::stored(StrictAnswer::amount($campaign['price']), 6);

                $campaigns[] = new NetworkCampaign(
                    id: $id,
                    name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                    format: self::FORMATS[$campaign['ad_format'] ?? ''] ?? null,
                    bidModel: $bidModel,
                    bidMobile: $bid,
                    bidDesktop: $bid,
                    // Null is no limit in money.
                    dailyBudget: StrictAnswer::dailyBudget($campaign, 'daily_money_limit'),
                );
            }

            // The last page: any still wanted aren't the account's.
            if ($page >= StrictAnswer::count($answer['meta']['last_page'] ?? null)) {
                break;
            }

            if ($wanted !== [] && $page === self::MOST_PAGES) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        return $campaigns;
    }

    /**
     * What a day cost, by one breakdown.
     *
     * @param  array<string, string|list<string>>  $by
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function statistics(ConnectorSession $session, string $networkDay, array $by): array
    {
        return StrictAnswer::rows($this->json($this->get($session, '/campaign-statistics', [...$by, 'start_date' => $networkDay, 'end_date' => $networkDay]))['data'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @throws ConnectorException
     */
    private function get(ConnectorSession $session, string $path, array $query = []): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_token'))->get($this->base.$path, $query));
    }

    /** No limit is documented: a call a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 1_000;
    }
}
