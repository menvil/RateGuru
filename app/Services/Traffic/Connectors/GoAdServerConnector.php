<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * The API of GoAdServer, the software ReachEffect runs on: every network of
 * it has the same API at its own panel's address, its reference and file
 * there too (https://panel.reacheffect.com/api/docs). The key is a bearer
 * token. A source (`subid`) is a site here and an ad zone a zone: one report
 * gives a day's spend by campaign and both.
 *
 * What a campaign blocks is in filters, lists of their own that reach one
 * campaign, several or all of them: read, every one that reaches it;
 * written, only one that lists this campaign alone, made when there is none.
 *
 * The answer to a report names the zone its days are counted in. It is held
 * to the one the network is described with, which for ReachEffect is a guess
 * — the platform is Dutch, and its reference shows Europe/Amsterdam: a wrong
 * one fails the connection at once, never files a day under another.
 *
 * A dollar account only. Unverified until checked on a real key.
 */
final class GoAdServerConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    /** The most rows a page of a report, and of the campaigns, may have. */
    private const int REPORT_PAGE = 1000;

    private const int CAMPAIGNS_PAGE = 200;

    /** Pages an answer may take before it is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** Campaigns that filters can be tied to. */
    private const array FILTERED_TYPES = ['ron', 'cpm', 'rtb'];

    /** @var array<array-key, array<mixed>>|null the account's campaigns, by ID: a connector is made for one turn, and asks for them once */
    private ?array $campaigns = null;

    /** @param  string  $panel  the address of the network's panel, without a slash at its end */
    public function __construct(
        private readonly TrafficConnector $network,
        private readonly string $panel,
    ) {}

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $account = $this->json($this->get($session, '/account'));
        $label = StrictAnswer::id($account['email'] ?? null);

        if (strtolower(StrictAnswer::id($this->json($this->get($session, '/funds'))['currency'] ?? null)) !== 'usd') {
            throw new ConnectorException(TrafficConnectorFailure::Currency);
        }

        // The zone its days are in, before any is read.
        $this->report($session, CarbonImmutable::now(ConnectorDescription::of($this->network)->reportsIn)->toDateString(), 'group_by=campaign', 1);

        return new ConnectorAccount($label, 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $campaigns = array_values(array_filter($campaignIds, 'ctype_digit'));

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $rows = [];

        for ($page = 1; ; $page++) {
            $answer = $this->report($session, $networkDay, 'group_by=campaign,subid,adzone', $page);
            $found = StrictAnswer::rows($answer['rows'] ?? null);
            $rows = [...$rows, ...array_map($this->spendRow(...), $found)];

            if (count($rows) >= StrictAnswer::count($answer['total_rows'] ?? null)) {
                break;
            }

            // Fewer rows than it says there are, and no more to come: a page is missing.
            if ($found === [] || $page === self::MOST_PAGES) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        $total = (float) StrictAnswer::amount(is_array($answer['totals'] ?? null) ? $answer['totals']['paid'] ?? null : null);
        $sum = array_sum(array_map(fn (array $row): float => (float) $row['amount'], $rows));

        return new SpendDayReport(
            array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaigns, true))),
            // Each row is rounded to four decimals.
            abs($total - $sum) <= 0.01 + count($rows) * 0.00005,
        );
    }

    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::cases();
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach (array_intersect_key($this->accountCampaigns($session), array_flip($campaignIds)) as $id => $campaign) {
            // Two of the pay types bid for traffic; the others name what a conversion pays.
            $bidModel = match ($campaign['selling_type'] ?? null) {
                0 => 'click',
                1 => 'cpm',
                default => null,
            };
            $range = $bidModel === null || ! isset($campaign['bid_min']) ? [] : [$campaign['bid_min'], $campaign['bid_max'] ?? null];
            $bids = array_unique(array_map(fn (mixed $bid): string => TrafficMoney::stored(StrictAnswer::amount($bid), 6), $range));
            // A campaign whose ads bid otherwise for one country or zone than for another has no one bid to show.
            $bid = count($bids) === 1 ? reset($bids) : null;
            $budget = ($campaign['use_daily_budget'] ?? null) === false ? '0' : StrictAnswer::amount($campaign['daily_budget'] ?? 0);

            $campaigns[] = new NetworkCampaign(
                id: (string) $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: self::countries($campaign),
                devices: self::devices($campaign['device_type_ids'] ?? null),
                format: isset($campaign['ad_type_label']) ? (string) $campaign['ad_type_label'] : null,
                bidModel: $bid === null ? null : $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                // 0 is no limit.
                dailyBudget: TrafficMoney::stored($budget, 2),
            );
        }

        return $campaigns;
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site, TrafficBlockLevel::Zone];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        // Filters are asked for by the type of the campaign, which its ID alone doesn't say.
        $campaign = $this->accountCampaigns($session)[$campaignId] ?? throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        $type = $campaign['campaign_type'] ?? null;

        if (! in_array($type, self::FILTERED_TYPES, true)) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        $target = $level === TrafficBlockLevel::Site ? 'subid' : 'adzone';
        $lists = [];
        $own = [];

        foreach (StrictAnswer::rows($this->json($this->get($session, "/campaigns/{$type}/{$campaignId}/filters"))['filters'] ?? null) as $filter) {
            if (! is_bool($filter['active'] ?? null) || ! is_string($filter['filter_type'] ?? null)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            // One switched off in the panel blocks nothing.
            if (! $filter['active'] || ! in_array($filter['filter_type'], [$target.'_incl', $target.'_excl'], true)) {
                continue;
            }

            if ($filter['filter_type'] === $target.'_incl') {
                throw new ConnectorException(TrafficConnectorFailure::Unsupported);
            }

            $id = StrictAnswer::id($filter['filter_id'] ?? null);
            $list = $this->json($this->get($session, "/filters/{$target}_excl/{$id}"));

            if (! is_array($list['items'] ?? null)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $lists[$id] = array_values(array_map(StrictAnswer::id(...), $list['items']));

            // Every other campaign a list reaches would block what is added to it, and stop blocking what is taken off.
            if (($filter['applies_to'] ?? null) === 'listed_campaigns' && ($filter['managed_in'] ?? null) === 'filters' && array_map('strval', (array) ($list['campaign_ids'] ?? [])) === [$campaignId]) {
                $own[] = $id;
            }
        }

        return new CampaignBlockList(array_values(array_unique(array_merge([], ...array_values($lists)))), [
            'filter' => $target.'_excl', 'lists' => $lists, 'own' => $own, 'campaign' => $campaign,
        ]);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        ['filter' => $filter, 'lists' => $lists, 'own' => $own, 'campaign' => $campaign] = $list->from;
        // What is no ad zone's number, or no source at all, came with a click made up, and would get the rest refused with it.
        $add = array_values(array_filter($add, fn (string $ref): bool => $level === TrafficBlockLevel::Zone ? ctype_digit($ref) : preg_match('/\A[^\s\p{C}]{1,255}\z/u', $ref) === 1));
        $calls = [];

        foreach ($own as $id) {
            foreach (array_intersect($remove, $lists[$id]) as $ref) {
                $calls[] = fn (): Response => $this->send($session, 'DELETE', "/filters/{$filter}/{$id}/items/".rawurlencode($ref));
            }
        }

        if ($add !== []) {
            $calls[] = fn (): Response => $own === []
                ? $this->send($session, 'POST', '/filters', $this->newFilter($filter, $campaignId, $campaign, $add))
                : $this->send($session, 'POST', "/filters/{$filter}/{$own[0]}/items", ['items' => $add]);
        }

        return [$this->eachInTurn($calls), null];
    }

    /**
     * A block list for one campaign alone: one without an ad type, or
     * without a campaign, would block for every campaign of the account.
     *
     * @param  array<mixed>  $campaign
     * @param  list<string>  $refs
     * @return array<string, mixed>
     */
    private function newFilter(string $filter, string $campaignId, array $campaign, array $refs): array
    {
        $adType = StrictAnswer::count($campaign['ad_type'] ?? null);

        if ($adType === 0) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return [
            'type' => $filter,
            // Names are unique, and one switched off or emptied keeps its own.
            'name' => site_name()." campaign {$campaignId} ".CarbonImmutable::now()->format('YmdHis'),
            'ad_type' => $adType,
            'campaign_type' => $campaign['campaign_type'] === 'rtb' ? 'rtb' : 'ron',
            'campaign_ids' => [(int) $campaignId],
            'items' => $refs,
        ];
    }

    /**
     * A page of the day's report, of every campaign of the account, and of
     * that day: one it doesn't understand is answered with the last seven,
     * and one of another time zone holds other hours.
     *
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function report(ConnectorSession $session, string $networkDay, string $groupBy, int $page): array
    {
        $answer = $this->json($this->get($session, "/advertiser/stats?from={$networkDay}&to={$networkDay}&{$groupBy}&metrics=views,clicks,paid&per_page=".self::REPORT_PAGE."&page={$page}"));
        $zone = $answer['timezone'] ?? null;
        $midnight = fn (string $in): int => CarbonImmutable::parse($networkDay, $in)->getTimestamp();

        if (($answer['from'] ?? null) !== $networkDay || ($answer['to'] ?? null) !== $networkDay
            || ! in_array($zone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) || $midnight($zone) !== $midnight(ConnectorDescription::of($this->network)->reportsIn)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return $answer;
    }

    /**
     * @param  array<mixed>  $row
     * @return array{campaign: string, site: string, zone: string, amount: string, clicks: int, impressions: int}
     */
    private function spendRow(array $row): array
    {
        $source = $row['subid'] ?? null;

        // Traffic without a source has an empty one.
        if (! is_string($source)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return [
            'campaign' => StrictAnswer::id(is_array($row['campaign'] ?? null) ? $row['campaign']['id'] ?? null : null),
            'site' => trim($source),
            'zone' => StrictAnswer::id(is_array($row['adzone'] ?? null) ? $row['adzone']['id'] ?? null : null),
            'amount' => StrictAnswer::amount($row['paid'] ?? null),
            'clicks' => StrictAnswer::count($row['clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['views'] ?? null),
        ];
    }

    /**
     * @return array<array-key, array<mixed>>
     *
     * @throws ConnectorException
     */
    private function accountCampaigns(ConnectorSession $session): array
    {
        if ($this->campaigns !== null) {
            return $this->campaigns;
        }

        $fields = 'name,campaign_type,ad_type,ad_type_label,selling_type,daily_budget,use_daily_budget,countries,regions,device_type_ids,bid_min,bid_max';
        $campaigns = [];
        $read = 0;

        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $answer = $this->json($this->get($session, "/campaigns?fields={$fields}&per_page=".self::CAMPAIGNS_PAGE."&page={$page}"));
            $found = StrictAnswer::rows($answer['data'] ?? null);
            $read += count($found);

            foreach ($found as $campaign) {
                $id = StrictAnswer::id($campaign['id'] ?? null);

                // Each type has numbers of its own: of two alike, run of network is the one a self-serve account buys by.
                if (($campaigns[$id]['campaign_type'] ?? null) !== 'ron') {
                    $campaigns[$id] = $campaign;
                }
            }

            if ($read >= StrictAnswer::count($answer['total_rows'] ?? null)) {
                return $this->campaigns = $campaigns;
            }

            if ($found === []) {
                break;
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * Where a campaign is shown: its countries' codes, or `0` for all of them
     * unless it is narrowed by regions, which are numbers.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>|null
     */
    private static function countries(array $campaign): ?array
    {
        $countries = (string) ($campaign['countries'] ?? '');

        return match (true) {
            preg_match('/\A[A-Z]{2}(,[A-Z]{2})*\z/', $countries) === 1 => explode(',', $countries),
            $countries === '0' && (string) ($campaign['regions'] ?? '') === '0' => [],
            default => null,
        };
    }

    /**
     * 1 is a computer; 2 and 3 are a phone and a tablet, which the reference
     * has both ways round and are phones here alike; 0 is all.
     *
     * @return list<string>|null
     */
    private static function devices(mixed $types): ?array
    {
        $devices = array_map(fn (string $type): ?string => match ($type) {
            '1' => 'desktop',
            '2', '3' => 'mobile',
            default => null,
        }, explode(',', (string) $types));

        return match (true) {
            (string) $types === '0' => [],
            in_array(null, $devices, true) => null,
            default => array_values(array_unique($devices)),
        };
    }

    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->send($session, 'GET', $path);
    }

    /** @param  array<string, mixed>|null  $body */
    private function send(ConnectorSession $session, string $method, string $path, ?array $body = null): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client
            ->withToken((string) $session->get('api_key'))
            ->send($method, $this->panel.'/api/v1'.$path, $body === null ? [] : ['json' => $body]));
    }

    /** 60 calls a minute, counted from the first of them. */
    private function pauseBetweenCalls(): int
    {
        return 1_100;
    }
}
