<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Enums\TrafficDevice;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Locale;

/**
 * RichAds' API for advertisers (https://api.richads.com/public/doc/api,
 * version 2.0): a key its manager opens, sent as a bearer token. Statistics
 * take two breakdowns at most: a day by campaign, then each campaign that
 * cost something by site. A site is a string of 32 characters, the same in
 * the link's [SITE_ID], in the report and in the list of blocked ones.
 *
 * That list is replaced whole: read, changed and sent back, and the answer is
 * the list as it now is. A campaign with a whitelist is left alone, and one
 * with a target CPA, whose sites RichAds chooses itself, refuses every change.
 *
 * Not documented: the time zone of a day, taken for UTC, the one zone the API
 * names, and how many calls it takes. Unverified until checked on a real key.
 */
final class RichAdsConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://api.richads.com/api/v2';

    /** A site's ID, "ffe503a2423fcc198934db135cb3f910"; one that isn't written so gets the whole list refused. */
    private const string SITE = '/\A[0-9a-z]{32}\z/i';

    /** Rows or campaigns asked for at a time, the most it gives. */
    private const int PAGE = 100;

    /** Pages an answer may take before it is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** What a campaign shows, by its `type`. */
    private const array FORMATS = ['push' => 'Push', 'pops' => 'Popunder', 'display' => 'Banner', 'pre_roll_video' => 'Pre-roll', 'xml_native' => 'Native', 'telegram' => 'Telegram'];

    /** What a bid is for, by the campaign's `type`: said of these alone (CampaignBudgetDTO, `maxBid`). */
    private const array BIDS = ['push' => 'click', 'display' => 'click', 'pops' => 'cpm'];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $account = $this->read($session, '/users/me');

        if (strtoupper(StrictAnswer::id($this->read($session, '/balance')['currency'] ?? null)) !== 'USD') {
            throw new ConnectorException(TrafficConnectorFailure::Currency);
        }

        return new ConnectorAccount('RichAds account '.StrictAnswer::id($account['id'] ?? null), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        $day = ['dateFrom' => $networkDay, 'dateTo' => $networkDay];
        $costs = [];

        // Every campaign of the account, not only those asked about: an ID made up in a click is never asked for.
        foreach ($this->everyOne($session, '/stats', [...$day, 'groupBy' => 'campaign-id']) as $row) {
            $id = StrictAnswer::id($row['groupKey1'] ?? null);

            if (! ctype_digit($id)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $costs[$id] = StrictAnswer::amount($row['spend'] ?? null);
        }

        // Past 10,000 sites the ones that cost least are left out: the campaign's day then doesn't add up, and stays open.
        return SpendDayReport::campaignByCampaign($campaignIds, $costs, fn (string $id): array => array_map(
            fn (array $row): array => $this->spendRow($row, $networkDay),
            StrictAnswer::rows($this->ofCampaign($session, '/campaigns/'.$id.'/stats', [...$day, 'groupBy' => 'date,site-id'])),
        ));
    }

    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::cases();
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach ($campaignIds === [] ? [] : $this->everyOne($session, '/campaigns') as $campaign) {
            $id = StrictAnswer::id($campaign['id'] ?? null);

            if (! in_array($id, $campaignIds, true)) {
                continue;
            }

            $type = is_string($campaign['type'] ?? null) ? $campaign['type'] : '';
            $budget = is_array($campaign['budget'] ?? null) ? $campaign['budget'] : [];
            $targeting = is_array($campaign['targeting'] ?? null) ? $campaign['targeting'] : [];
            // Given a target price of a conversion, RichAds chooses the bids itself.
            $bidModel = isset($budget['maxBid']) && ! isset($budget['cpaGoal']) ? self::BIDS[$type] ?? null : null;
            $bid = $bidModel === null ? null : TrafficMoney::stored(StrictAnswer::amount($budget['maxBid']), 6);

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: self::countryOf($targeting),
                devices: self::devicesOf($targeting),
                format: self::FORMATS[$type] ?? null,
                bidModel: $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                dailyBudget: ($budget['budgetPeriod'] ?? null) === 'perDay' ? TrafficMoney::stored(StrictAnswer::amount($budget['budgetAmount'] ?? null), 2) : '0',
            );
        }

        return $campaigns;
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $sources = $this->ofCampaign($session, '/campaigns/'.$campaignId.'/sources');

        if (! is_array($sources['whiteList'] ?? null) || ! is_array($sources['blockList'] ?? null)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        if ($sources['whiteList'] !== []) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return new CampaignBlockList(array_values(array_map(StrictAnswer::id(...), $sources['blockList'])));
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // A site written as none of the network's came with a click made up: sent, it would get the others refused.
        $add = array_values(preg_grep(self::SITE, $add) ?: []);

        if ($add === [] && $remove === []) {
            return [null, $list->refs];
        }

        $response = $this->outsideTheReport(fn (): Response => $this->call(fn (PendingRequest $client): Response => $client
            ->withToken((string) $session->get('api_key'))
            ->put(self::BASE.'/campaigns/'.$campaignId.'/sources/blocklist', $this->rewritten($list, $add, $remove))));

        return [$response->status(), array_values(array_map(StrictAnswer::id(...), $this->json($response)))];
    }

    /**
     * @param  array<mixed>  $row
     * @return array{site: string, zone: string, amount: string, clicks: int, impressions: int}
     *
     * @throws ConnectorException
     */
    private function spendRow(array $row, string $networkDay): array
    {
        $site = StrictAnswer::id($row['groupKey2'] ?? null);

        // A site by its name would match no click, and another day's row be counted in this one.
        if (preg_match(self::SITE, $site) !== 1 || substr(StrictAnswer::id($row['groupKey1'] ?? null), 0, 10) !== $networkDay) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return [
            'site' => $site,
            'zone' => '',
            'amount' => StrictAnswer::amount($row['spend'] ?? null),
            'clicks' => StrictAnswer::count($row['clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['impressions'] ?? null),
        ];
    }

    /**
     * The one country a campaign is for, named by three letters, which ICU
     * reads as the two the site knows it by; nothing where it knows none.
     *
     * @param  array<mixed>  $targeting
     * @return list<string>|null
     */
    private static function countryOf(array $targeting): ?array
    {
        $country = $targeting['country'] ?? null;
        $code = is_string($country) && preg_match('/\A[A-Z]{3}\z/i', $country) === 1 ? (string) Locale::getRegion('und_'.$country) : '';

        return strlen($code) === 2 ? [$code] : null;
    }

    /**
     * The devices a campaign is for, a tablet being mobile, and none named
     * for both of them.
     *
     * @param  array<mixed>  $targeting
     * @return list<string>|null
     */
    private static function devicesOf(array $targeting): ?array
    {
        $types = is_array($targeting['deviceTypes'] ?? null) ? $targeting['deviceTypes'] : [];
        $devices = array_values(array_unique(array_map(fn (mixed $type): ?string => match ($type) {
            'Mobile', 'Tablet' => TrafficDevice::Mobile->value,
            'Desktop' => TrafficDevice::Desktop->value,
            default => null,
        }, $types)));

        return match (true) {
            $devices === [], in_array(null, $devices, true) => null,
            count($devices) === 2 => [],
            default => $devices,
        };
    }

    /**
     * Every row of an answer that comes in pages.
     *
     * @param  array<string, string>  $query
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function everyOne(ConnectorSession $session, string $path, array $query = []): array
    {
        $rows = [];

        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $answer = $this->read($session, $path, [...$query, 'page' => $page, 'perPage' => self::PAGE]);
            $rows = [...$rows, ...StrictAnswer::rows($answer['data'] ?? null)];
            $pages = is_array($answer['pagination'] ?? null) ? $answer['pagination'] : [];

            // The first page given again for the second would be counted twice.
            if (StrictAnswer::count($pages['page'] ?? null) !== $page) {
                break;
            }

            if ($page >= StrictAnswer::count($pages['totalPages'] ?? null)) {
                return $rows;
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /** One it doesn't have, or another account's (403); a key refused is a 401. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return in_array($exception->httpStatus, [403, 404], true);
    }

    /** Its limit isn't published: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }

    /**
     * What is asked of one campaign: a refusal is of that, not of the key.
     *
     * @param  array<string, int|string>  $query
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function ofCampaign(ConnectorSession $session, string $path, array $query = []): array
    {
        return $this->json($this->outsideTheReport(fn (): Response => $this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_key'))->get(self::BASE.$path, $query))));
    }

    /**
     * @param  array<string, int|string>  $query
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function read(ConnectorSession $session, string $path, array $query = []): array
    {
        return $this->json($this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_key'))->get(self::BASE.$path, $query)));
    }
}
