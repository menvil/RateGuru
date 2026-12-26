<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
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
 * Spots, a visit's zones, are blocked; for sites there is no call. The one for
 * spots sets those a campaign blocks or allows, and no answer shows them, nor
 * whether they are to allow: each change sends the whole list RateGuru knows,
 * to block, on the administrator's word (ReplacesBlockLists). That it takes
 * the place of the one there is, is how the panel keeps them, not written; so
 * is that `[SPOT_ID]` brings the number the panel shows (`tds_id`), by which
 * the network's own is looked up.
 *
 * Costs are in dollars by the file, prices and limits by the help, which has
 * the days in UTC. Not documented: whether the last day asked for is counted
 * in, and how often the API may be called. Unverified until checked on the
 * owner's keys.
 */
final class ClickAdillaConnector implements ReadsCampaigns, ReadsSpend, ReplacesBlockLists, TrafficNetworkConnector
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

    /** Calls that ask for spots by the numbers shown, a turn: each takes a second, in which no other network is spoken to. */
    private const int MOST_LOOK_UPS = 40;

    private int $lookUps = 0;

    /** @var array<array-key, string|null> the network's own number of each spot looked up, by the one it shows; null for one it doesn't know */
    private array $spots = [];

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

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Zone];
    }

    public function listable(ConnectorSession $session, TrafficBlockLevel $level, array $refs): array
    {
        $known = array_map('strval', array_keys($this->spots($session, $refs)));

        return [$known, array_values(array_filter($this->numbers($refs), fn (string $ref): bool => ! array_key_exists($ref, $this->spots)))];
    }

    public function replaceBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, array $refs): array
    {
        if ($this->numbers([$campaignId]) === []) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $spots = $this->spots($session, $refs);
        // 0 denies the campaign these spots; 1, which is never sent, would leave it them alone.
        $list = implode('&', ['accept=0', ...array_map(fn (string $id): string => 'spot_ids[]='.$id, array_values($spots))]);

        try {
            $response = $this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_token'))->send('POST', "{$this->base}/campaigns/{$campaignId}/targets/spot?{$list}"));
        } catch (ConnectorException $exception) {
            // The list goes in the address, which can be only so long.
            throw $exception->httpStatus === 414 ? new ConnectorException(TrafficConnectorFailure::LimitReached, 414) : $exception;
        }

        // It answers with nothing: the list is what was sent.
        return [$response->status(), array_map('strval', array_keys($spots))];
    }

    /**
     * The network's own numbers of the spots it knows, by the ones it shows.
     *
     * @param  list<string>  $refs
     * @return array<array-key, string>
     *
     * @throws ConnectorException
     */
    private function spots(ConnectorSession $session, array $refs): array
    {
        $unasked = array_values(array_filter($this->numbers($refs), fn (string $ref): bool => ! array_key_exists($ref, $this->spots)));

        if ($unasked !== []) {
            $this->lookUp($session, $unasked);
        }

        $known = [];

        foreach ($refs as $ref) {
            if (isset($this->spots[$ref])) {
                $known[$ref] = $this->spots[$ref];
            }
        }

        return $known;
    }

    /**
     * Asks for spots by the numbers shown. Whether one the network doesn't
     * know is left out or gets the rest refused isn't written: refused
     * together, they are asked for by halves, until it is alone — or the turn
     * has made as many such calls as it may, and those not asked of are left
     * unsaid.
     *
     * @param  non-empty-list<string>  $refs
     *
     * @throws ConnectorException
     */
    private function lookUp(ConnectorSession $session, array $refs): void
    {
        if ($this->lookUps++ >= self::MOST_LOOK_UPS) {
            return;
        }

        try {
            $answer = $this->json($this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_token'))
                ->post($this->base.'/spots/collection', ['tds_ids' => array_map(intval(...), $refs)])));
        } catch (ConnectorException $exception) {
            if ($exception->failure !== TrafficConnectorFailure::Rejected) {
                throw $exception;
            }

            if (count($refs) > 1) {
                foreach (array_chunk($refs, max(1, intdiv(count($refs) + 1, 2))) as $half) {
                    $this->lookUp($session, $half);
                }

                return;
            }

            $answer = ['data' => []];
        }

        $this->spots += array_fill_keys($refs, null);

        foreach (StrictAnswer::rows($answer['data'] ?? null) as $spot) {
            $this->spots[StrictAnswer::id($spot['tds_id'] ?? null)] = StrictAnswer::id($spot['id'] ?? null);
        }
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
