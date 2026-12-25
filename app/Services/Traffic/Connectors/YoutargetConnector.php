<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Youtarget's API for advertisers, by its file
 * (https://advert-cabinet.youtarget.com/api/v2/docs.json) and the help beside
 * it (https://docs.youtarget.com/advertiser/en/). A report takes any
 * groupings at once: a day is one call, by campaign and zone, for all the
 * account's campaigns, held to the report's own total. Unasked, it counts
 * days in UTC+3 and money in roubles: both are always said.
 *
 * A campaign blocks zones by the black lists linked to it — "filters", kept
 * in a library and shared by the campaigns linked — and by those turned off
 * among its coefficients, which are a list too. Blocks go to a list of the
 * campaign's own, made and linked with its first one: never to a list of the
 * administrator's, which others may share. A list can't be empty: the one its
 * last zone leaves is unlinked.
 *
 * An account in another currency is refused by its campaigns, the one place
 * that says it. Not documented: how often the API may be called, and what it
 * answers about a campaign of somebody else's, so only the account's own are
 * ever named. Unverified until checked on the owner's token.
 */
final class YoutargetConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://advert-cabinet.youtarget.com/api/v2';

    /** The dollar as a report is asked for in it, by its ISO number. */
    private const int DOLLAR = 840;

    /** The dollar as a campaign says its currency, by the network's own list (GET /dictionaries/currencies). */
    private const int CAMPAIGN_IN_DOLLARS = 3;

    /** The most a page of any list holds. */
    private const int PAGE = 100;

    /** Pages a list may take before it is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** A zone's ID: the source's number and the slot there, which may be empty. */
    private const string ZONE = '/\A\d+:[^\s,]*\z/';

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $user = $this->json($this->get($session, '/user/detail'));
        $email = StrictAnswer::id($user['email'] ?? null);
        // The account doesn't say its currency, its campaigns do: one without any yet is asked again by every read of them.
        $this->inDollars($this->items($this->get($session, '/campaigns?skip_stat=true&per_page='.self::PAGE)));

        return new ConnectorAccount((string) ($user['name'] ?? '') ?: $email, 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $campaigns = $this->numbers($campaignIds);

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $report = $this->json($this->call(fn (PendingRequest $client): Response => $this->signed($client, $session)->post(self::BASE.'/stat/report', [
            'date_from' => $networkDay,
            'date_to' => $networkDay,
            'timezone' => 0,
            'currency_num' => self::DOLLAR,
            'timestep' => 'day',
            'group_by' => ['datetime', 'campaign_id', 'zone'],
            'metrics' => ['advspent', 'clicks', 'imps'],
        ])));
        $rows = array_map(fn (array $row): array => $this->spendRow($row, $networkDay), StrictAnswer::rows($report['items'] ?? null));
        $summary = is_array($report['summary'] ?? null) ? $report['summary'] : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        // A day with nothing in it may say no total; one with rows says it.
        $short = TrafficMoney::of($rows === [] && ! isset($summary['advspent']) ? 0 : StrictAnswer::amount($summary['advspent'] ?? null));

        foreach ($rows as $row) {
            $short = $short->minus(TrafficMoney::of($row['amount']));
        }

        return new SpendDayReport(
            array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaigns, true))),
            // Less than a cent is the network's rounding of its rows; a whole one is a row missing.
            $short->abs()->isLessThan('0.01'),
        );
    }

    /** Everything but the devices: a campaign may be one for phones by its operating systems alone. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $found = $this->read($session, $campaignIds);
        $countries = $this->countries($session, array_map('strval', array_keys($found)));

        return array_values(array_map(function (array $campaign) use ($session, $countries): NetworkCampaign {
            $id = StrictAnswer::id($campaign['id']);
            // What `cost` is the price of: a thousand impressions, the most paid for them, or a click. A conversion's is neither.
            $model = match ($campaign['payment_model'] ?? null) {
                'cpm', 'smart_cpm' => 'cpm',
                'cpc', 'smart_cpc' => 'click',
                default => null,
            };
            $bid = $model === null ? null : TrafficMoney::stored(StrictAnswer::amount($campaign['cost'] ?? null), 6);
            $budget = $this->json($this->get($session, '/campaigns/'.$id.'/limits'))['limit_money_day'] ?? null;

            return new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: $countries[$id] ?? null,
                format: isset($campaign['ad_format']) ? ucfirst((string) $campaign['ad_format']) : null,
                bidModel: $model,
                bidMobile: $bid,
                bidDesktop: $bid,
                // Null is no limit.
                dailyBudget: TrafficMoney::stored(StrictAnswer::amount($budget ?? 0), 2),
            );
        }, $found));
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Zone];
    }

    /**
     * Every zone the campaign's black lists hold, those linked from the
     * library and the one of zones turned off. A white list linked beside
     * them says nothing of these: a zone on both is blocked.
     */
    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        // Asked for by an ID that isn't the account's, the lists would come back empty, not refused.
        if ($this->read($session, [$campaignId]) === []) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $linked = $this->lists($session, 'object_id='.$campaignId.'&status=user');
        $off = $this->lists($session, 'object_id='.$campaignId.'&status=selective_coeffs');

        return new CampaignBlockList(array_merge([], ...array_column([...$linked, ...$off], 'items')), ['linked' => $linked, 'off' => array_merge([], ...array_column($off, 'items'))]);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // A zone that came with a click as anything else is none of the network's.
        $add = array_values((array) preg_grep(self::ZONE, $add));
        $own = $this->ownListName($campaignId);
        $calls = [];

        foreach ($list->from['linked'] as $filter) {
            $gets = $filter['name'] === $own ? $add : [];
            $zones = array_values(array_diff([...$filter['items'], ...$gets], $remove));
            $add = array_values(array_diff($add, $gets));

            if ($zones !== $filter['items']) {
                $calls[] = fn (): Response => $zones === []
                    ? $this->send($session, 'DELETE', '/filters/add_remove/'.$filter['id'].'?obj_id='.$campaignId)
                    : $this->write($session, $filter['id'], $filter['name'], $zones);
            }
        }

        foreach (array_intersect($remove, $list->from['off']) as $zone) {
            $calls[] = fn (): Response => $this->send($session, 'PUT', '/selective_coeffs/filter', ['campaign_id' => (int) $campaignId, 'zone_id' => $zone, 'enabled' => true]);
        }

        if ($add !== []) {
            $calls[] = fn (): Response => $this->link($session, $campaignId, $own, $add);
        }

        return [$this->eachInTurn($calls), null];
    }

    /**
     * Gives the campaign its own list, with the zones it is to block: the one
     * of that name that an unblock unlinked before, else a new one.
     *
     * @param  list<string>  $zones
     *
     * @throws ConnectorException
     */
    private function link(ConnectorSession $session, string $campaignId, string $name, array $zones): Response
    {
        $kept = array_values(array_filter($this->lists($session, 'status=user&search_term='.rawurlencode($name)), fn (array $filter): bool => $filter['name'] === $name));

        if ($kept !== []) {
            $id = $kept[0]['id'];
            $this->write($session, $id, $name, $zones);
        } else {
            $made = $this->json($this->send($session, 'POST', '/filters', $this->blackList($name, $zones)));
            $id = StrictAnswer::id($made['id'] ?? null);
        }

        return $this->send($session, 'POST', '/filters/add_remove/'.$id, ['obj_id' => (int) $campaignId]);
    }

    /** @param  list<string>  $zones */
    private function write(ConnectorSession $session, string $id, string $name, array $zones): Response
    {
        return $this->send($session, 'PUT', '/filters/'.$id, $this->blackList($name, $zones));
    }

    /**
     * @param  list<string>  $zones
     * @return array<string, mixed>
     */
    private function blackList(string $name, array $zones): array
    {
        return ['name' => $name, 'target_type' => 'zone_id', 'condition' => 'deny', 'items' => $zones];
    }

    /** A name takes a hundred characters at most. */
    private function ownListName(string $campaignId): string
    {
        return mb_substr('Campaign '.$campaignId.': blocked by '.site_name(), 0, 100);
    }

    /**
     * The black lists of zones there are to a question. One the network's own
     * automation fills is among them, and refuses to be written.
     *
     * @return list<array{id: string, name: string, items: list<string>}>
     *
     * @throws ConnectorException
     */
    private function lists(ConnectorSession $session, string $query): array
    {
        $lists = [];

        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $answer = $this->json($this->get($session, '/filters?condition=deny&'.$query.'&per_page='.self::PAGE.'&page='.$page));

            foreach (StrictAnswer::rows($answer['items'] ?? null) as $filter) {
                if (($filter['target_type'] ?? null) !== 'zone_id' || ($filter['condition'] ?? null) === 'allow') {
                    continue;
                }

                $zones = $filter['items'] ?? null;

                if (! is_array($zones) || ($filter['condition'] ?? null) !== 'deny') {
                    throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
                }

                $lists[] = ['id' => StrictAnswer::id($filter['id'] ?? null), 'name' => (string) ($filter['name'] ?? ''), 'items' => array_values(array_map(StrictAnswer::id(...), $zones))];
            }

            if (! ($answer['page_info']['has_next'] ?? throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse))) {
                return $lists;
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * Those of the account's campaigns there are among the IDs, by their ID.
     *
     * @param  list<string>  $campaignIds
     * @return array<array-key, array<mixed>>
     *
     * @throws ConnectorException
     */
    private function read(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach (array_chunk($this->numbers($campaignIds), self::PAGE) as $ids) {
            foreach ($this->inDollars($this->items($this->get($session, '/campaigns?skip_stat=true&per_page='.self::PAGE.'&'.$this->named($ids)))) as $campaign) {
                $id = StrictAnswer::id($campaign['id'] ?? null);

                if (in_array($id, $ids, true)) {
                    $campaigns[$id] = $campaign;
                }
            }
        }

        return $campaigns;
    }

    /**
     * The countries each campaign is for: not known for one that names those
     * it isn't for, nor for one narrowed to a region or a city — whose code
     * may read as another country's, so the network is asked which are.
     *
     * @param  list<string>  $campaignIds  the account's own
     * @return array<array-key, list<string>>
     *
     * @throws ConnectorException
     */
    private function countries(ConnectorSession $session, array $campaignIds): array
    {
        $places = [];

        foreach (array_chunk($campaignIds, self::PAGE) as $ids) {
            foreach ($this->items($this->get($session, '/campaigns/targeting_list?'.$this->named($ids))) as $campaign) {
                foreach (($campaign['geo_exclude'] ?? null) === false ? StrictAnswer::rows($campaign['geos'] ?? null) : [] as $place) {
                    $places[StrictAnswer::id($campaign['id'] ?? null)][StrictAnswer::count($place['geoname_id'] ?? null)] = strtoupper((string) ($place['code'] ?? ''));
                }
            }
        }

        if ($places === []) {
            return [];
        }

        $asked = ['geoname_ids' => array_values(array_unique(array_merge(...array_map('array_keys', array_values($places))))), 'geo_type' => 'country', 'per_page' => 500];
        $countries = array_flip(array_map(fn (array $place): int => StrictAnswer::count($place['geoname_id'] ?? null), $this->items($this->send($session, 'POST', '/geos', $asked))));

        return array_map('array_values', array_filter($places, fn (array $codes): bool => array_diff_key($codes, $countries) === [] && preg_grep('/\A[A-Z]{2}\z/', $codes, PREG_GREP_INVERT) === []));
    }

    /**
     * @param  list<array<mixed>>  $campaigns
     * @return list<array<mixed>>
     *
     * @throws ConnectorException when one is in another currency
     */
    private function inDollars(array $campaigns): array
    {
        foreach ($campaigns as $campaign) {
            if (StrictAnswer::count($campaign['currency_id'] ?? null) !== self::CAMPAIGN_IN_DOLLARS) {
                throw new ConnectorException(TrafficConnectorFailure::Currency);
            }
        }

        return $campaigns;
    }

    /**
     * A row of the report. A zone the network couldn't tell is said to be
     * none, and what it cost is then the campaign's.
     *
     * @param  array<mixed>  $row
     * @return array{campaign: string, site: string, zone: string, amount: string, clicks: int, impressions: int}
     *
     * @throws ConnectorException
     */
    private function spendRow(array $row, string $networkDay): array
    {
        if (substr(StrictAnswer::id($row['datetime'] ?? null), 0, 10) !== $networkDay || ! array_key_exists('zone', $row)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return [
            'campaign' => StrictAnswer::id($row['campaign_id'] ?? null),
            'site' => '',
            'zone' => $row['zone'] === null ? '' : StrictAnswer::id($row['zone']),
            'amount' => StrictAnswer::amount($row['advspent'] ?? null),
            'clicks' => StrictAnswer::count($row['clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['imps'] ?? null),
        ];
    }

    /**
     * What a list holds, which every one has under `items`.
     *
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function items(Response $response): array
    {
        return StrictAnswer::rows($this->json($response)['items'] ?? null);
    }

    /** @param  list<string>  $ids */
    private function named(array $ids): string
    {
        return implode('&', array_map(fn (string $id): string => 'id='.$id, $ids));
    }

    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->send($session, 'GET', $path);
    }

    /** @param  array<string, mixed>  $body */
    private function send(ConnectorSession $session, string $method, string $path, array $body = []): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $this->signed($client, $session)->send($method, self::BASE.$path, $body === [] ? [] : ['json' => $body]));
    }

    private function signed(PendingRequest $client, ConnectorSession $session): PendingRequest
    {
        return $client->withHeaders(['Authorization' => 'token '.$session->get('api_token')]);
    }

    /** The network writes no limit: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
