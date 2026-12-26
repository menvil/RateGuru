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
use Illuminate\Support\Str;

/**
 * Clickaine's API, by the file its panel shows to an account and by the
 * panel's own script, which calls the same addresses. The key is a header. A
 * day is one report by campaign and source, a source being the host an ad was
 * shown on: `{hostId}` in a link and a site here.
 *
 * The file shows a report's totals and never a row. That rows come under
 * `stats`, that `source` is a grouping whose rows name the host `pageHostID`,
 * a row for each publisher it was bought from, and that `overallTotal` is of
 * every row, is read in the script. Not seen anywhere: a report by campaign
 * and source at once, two groupings the panel doesn't ask for together.
 *
 * A campaign blocks by its own rules, which the API shows and doesn't
 * change, and by the filters it names, kept beside the campaigns and named
 * by any number of them. All are read; one is changed only while this
 * campaign alone names it, and a campaign with none it could add to is given
 * a new one. The panel keeps a mainstream campaign's sources in a list apart,
 * taken for `mainstreamHostIDs` of the file.
 *
 * Dollars, by its panel's own sign. Not documented: how often it may be
 * called. Unverified until checked on the owner's key.
 */
final class ClickaineConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://api.clickaine.com';

    /** Rows of a report asked for at a time: the most the panel asks for, since the file names none. */
    private const int ROWS = 300;

    /** Campaigns, or filters, asked for at a time; the network may give fewer. */
    private const int PAGE = 100;

    /** Pages an answer may take before it is taken for one that never ends. */
    private const int MOST_PAGES = 300;

    /** @var array<array-key, array<mixed>>|null the account's campaigns, by ID: a connector is made for one turn, and asks for them once */
    private ?array $campaigns = null;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        StrictAnswer::amount($this->get($session, '/v1/public/finance/balance')['balanceCommon'] ?? null);

        // The API doesn't say whose account the key opens.
        return new ConnectorAccount('Clickaine account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        $zone = ConnectorDescription::of(TrafficConnector::Clickaine)->reportsIn;
        $rows = [];
        $read = 0;

        for ($page = 1; ; $page++) {
            // Every campaign of the account, not only those asked about: an ID made up in a click never gets the day refused.
            $report = $this->get($session, '/v2/public/advertiser/stats/campaign,source', [
                'from' => $networkDay.' 00:00:00',
                'to' => $networkDay.' 23:59:59',
                // The file spells it one way, the panel the other.
                'timeZone' => $zone,
                'timezone' => $zone,
                // By the columns the panel orders each by: without an order, two pages may hold the same row.
                'orderBy' => '[{"column":"pageHostID","direction":"desc"},{"column":"campaignID","direction":"desc"}]',
                'offset' => (string) $read,
                'limit' => (string) self::ROWS,
            ]);
            $all = StrictAnswer::count($report['totalRows'] ?? null);
            // A report of no rows may leave them out.
            $found = StrictAnswer::rows($report['stats'] ?? ($all === 0 ? [] : null));
            $read += count($found);

            foreach ($found as $row) {
                $campaign = StrictAnswer::id($row['campaignID'] ?? null);
                $site = StrictAnswer::id($row['pageHostID'] ?? null);
                $same = $rows[$campaign.'|'.$site] ?? ['amount' => 0, 'clicks' => 0, 'impressions' => 0];

                // A host bought from two publishers is one site.
                $rows[$campaign.'|'.$site] = [
                    'campaign' => $campaign,
                    'site' => $site,
                    'zone' => '',
                    'amount' => TrafficMoney::stored(TrafficMoney::of($same['amount'])->plus(TrafficMoney::of(StrictAnswer::amount($row['spendings'] ?? null)))),
                    'clicks' => $same['clicks'] + StrictAnswer::count($row['clicks'] ?? null),
                    'impressions' => $same['impressions'] + StrictAnswer::count($row['impressions'] ?? null),
                ];
            }

            if ($read >= $all) {
                return SpendDayReport::ofAccount(array_values($rows), is_array($report['overallTotal'] ?? null) ? $report['overallTotal']['spendings'] ?? null : null, $campaignIds);
            }

            // Fewer rows than it says there are, and no more to come: a page is missing.
            if ($found === [] || $page === self::MOST_PAGES) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }
    }

    /** Everything but the devices: a campaign may be one for phones by its operating systems alone. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $found = array_intersect_key($this->accountCampaigns($session), array_flip($campaignIds));
        $codes = null;

        return array_values(array_map(function (array $campaign) use ($session, &$codes): NetworkCampaign {
            $target = self::targetOf($campaign);
            $numbers = self::ids($target['allowed'], 'countries');
            // Countries are numbers of the network's own, whose list is only asked for where a campaign names one.
            $codes ??= $numbers === [] ? null : $this->countryCodes($session);
            $countries = array_values(array_intersect_key($codes ?? [], array_flip($numbers)));
            // A price for a click or for a thousand impressions; a conversion's is neither, and SmartBid sets its own.
            $bidModel = match ($campaign['payType'] ?? null) {
                'cpc' => 'click',
                'cpm' => 'cpm',
                default => null,
            };
            $bid = $bidModel === null || ($campaign['autobidder'] ?? null) !== false || ! isset($target['bid']) ? null : TrafficMoney::stored(StrictAnswer::amount($target['bid']), 6);

            return new NetworkCampaign(
                id: StrictAnswer::id($campaign['id'] ?? null),
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                // Not known for one open to all but a few, nor where a number isn't on the network's own list.
                countries: self::ids($target['disallowed'], 'countries') === [] && count($countries) === count($numbers) ? $countries : null,
                // As the network names it: "nativeAds" is "Native ads".
                format: is_string($campaign['adFormat'] ?? null) ? ucfirst(strtolower(Str::headline($campaign['adFormat']))) : null,
                bidModel: $bid === null ? null : $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                // 0 is no limit.
                dailyBudget: StrictAnswer::dailyBudget($campaign, 'dailyBudget'),
            );
        }, $found));
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        $campaign = $this->accountCampaigns($session)[$campaignId] ?? throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        $target = self::targetOf($campaign);
        $kind = self::kindOf($target);

        if (self::ids($target['allowed'], $kind) !== []) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        $blocked = self::ids($target['disallowed'], $kind);
        $filters = [];

        foreach (self::filtersOf($campaign) as $id) {
            $allowed = $this->filter($session, $id, 'allowed');

            if (self::ids($allowed, $kind) !== []) {
                throw new ConnectorException(TrafficConnectorFailure::Unsupported);
            }

            $own = array_filter($this->accountCampaigns($session), fn (array $other): bool => in_array($id, self::filtersOf($other), true)) === [$campaignId => $campaign];
            $filters[$id] = ['blocked' => self::ids($this->filter($session, $id, 'disallowed'), $kind), 'own' => $own, 'takes' => $own && array_filter($allowed) === []];
        }

        return new CampaignBlockList(array_values(array_unique(array_merge($blocked, ...array_column($filters, 'blocked')))), ['kind' => $kind, 'filters' => $filters]);
    }

    /** What is added goes to a filter of this campaign's alone that allows nothing, what is taken off comes off each of its own. */
    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        ['kind' => $kind, 'filters' => $filters] = $list->from;
        // A site that came with a click as anything but a number is none of the network's.
        $add = $this->numbers($add);
        $calls = [];

        foreach ($filters as $id => $filter) {
            $gets = $filter['takes'] ? $add : [];
            $add = array_values(array_diff($add, $gets));
            $ids = array_values(array_diff([...$filter['blocked'], ...$gets], $remove));

            if ($filter['own'] && $ids !== $filter['blocked']) {
                // The other rules of the filter stay as they are: only the one sent is replaced.
                $calls[] = fn (): Response => $this->change($session, 'PUT', '/v1/public/advertiser/targets/disallowed', [$kind => array_map(intval(...), $ids)], ['id' => (string) $id]);
            }
        }

        if ($add !== []) {
            $calls[] = fn (): Response => $this->blockInNewFilter($session, $campaignId, $kind, $add);
        }

        return [$this->eachInTurn($calls), null];
    }

    /**
     * Makes a filter for this campaign and has the campaign name it beside
     * those it names already. Making one doesn't say its number: it is found
     * by its name, which no other has.
     *
     * @param  list<string>  $add
     *
     * @throws ConnectorException
     */
    private function blockInNewFilter(ConnectorSession $session, string $campaignId, string $kind, array $add): Response
    {
        $name = site_name().' campaign '.$campaignId.' '.CarbonImmutable::now()->format('YmdHis');
        $this->change($session, 'POST', '/v1/public/advertiser/targets/disallowed', [$kind => array_map(intval(...), $add)], ['name' => $name]);
        $made = array_values(array_filter($this->everyOne($session, '/v1/public/advertiser/targets', 'targets'), fn (array $filter): bool => ($filter['name'] ?? null) === $name));

        // As the campaign is now: a filter given to it in the panel meanwhile stays with it.
        $this->campaigns = null;
        $filters = self::filtersOf($this->accountCampaigns($session)[$campaignId] ?? []);
        $this->campaigns = null;

        return $this->change($session, 'PATCH', '/v1/public/advertiser/campaign/'.$campaignId, ['targets' => array_map(intval(...), [...$filters, StrictAnswer::id($made[0]['id'] ?? null)])]);
    }

    /**
     * A campaign's own rules: what it allows and what it blocks, each null for no rule.
     *
     * @param  array<mixed>  $campaign
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private static function targetOf(array $campaign): array
    {
        $target = is_array($campaign['target'] ?? null) ? $campaign['target'] : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);

        foreach (['allowed', 'disallowed'] as $rules) {
            // The file's own examples of a mainstream campaign leave this kind of rule out.
            $target[$rules] = is_array($target[$rules] ?? null) ? $target[$rules] + ['mainstreamHostIDs' => null] : $target[$rules] ?? null;
        }

        return $target;
    }

    /**
     * @return array<array-key, string> two letters, by the network's number
     *
     * @throws ConnectorException
     */
    private function countryCodes(ConnectorSession $session): array
    {
        return array_filter(array_column(StrictAnswer::rows($this->get($session, '/v1/public/countries')), 'iso3166v1Alpha2', 'id'), fn (mixed $code): bool => is_string($code) && preg_match('/\A[A-Z]{2}\z/', $code) === 1);
    }

    /**
     * The rules a campaign's sources are listed by.
     *
     * @param  array<mixed>  $target
     */
    private static function kindOf(array $target): string
    {
        $categories = is_array($target['allowed']) ? $target['allowed']['siteCategories'] ?? null : null;

        return is_array($categories) && array_column($categories, 'category') === ['mainstream'] ? 'mainstreamHostIDs' : 'hosts';
    }

    /**
     * The numbers a set of rules lists of a kind; no rules, or null for the
     * kind, list none.
     *
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private static function ids(mixed $rules, string $kind): array
    {
        if ($rules === null) {
            return [];
        }

        $ids = is_array($rules) && array_key_exists($kind, $rules) ? $rules[$kind] ?? [] : null;

        return is_array($ids) ? array_values(array_map(StrictAnswer::id(...), $ids)) : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * The filters a campaign names.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private static function filtersOf(array $campaign): array
    {
        return self::ids($campaign, 'targets');
    }

    /**
     * What a filter allows, or what it blocks: each filter may do both.
     *
     * @param  'allowed'|'disallowed'  $rules
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function filter(ConnectorSession $session, string $id, string $rules): array
    {
        try {
            return $this->json($this->outsideTheReport(fn (): Response => $this->send($session, 'GET', "/v1/public/advertiser/targets/{$rules}", ['id' => $id])));
        } catch (ConnectorException $exception) {
            // It is the filter that wasn't found, not the campaign: a list not read, never a campaign the account doesn't have.
            throw $this->unknownCampaign($exception) ? new ConnectorException(TrafficConnectorFailure::UnexpectedResponse) : $exception;
        }
    }

    /**
     * @return array<array-key, array<mixed>>
     *
     * @throws ConnectorException
     */
    private function accountCampaigns(ConnectorSession $session): array
    {
        return $this->campaigns ??= array_column($this->everyOne($session, '/v1/public/advertiser/campaigns', 'campaigns'), null, 'id');
    }

    /**
     * Everything a list that comes in pages holds, each with its number.
     *
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function everyOne(ConnectorSession $session, string $path, string $what): array
    {
        $all = [];

        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $answer = $this->get($session, $path, ['offset' => (string) count($all), 'limit' => (string) self::PAGE]);
            $found = StrictAnswer::rows($answer[$what] ?? null);
            array_walk($found, fn (array $one): string => StrictAnswer::id($one['id'] ?? null));
            $all = [...$all, ...$found];

            if (count($all) >= StrictAnswer::count($answer['totalRows'] ?? null)) {
                return $all;
            }

            // Fewer than it says there are, and no more to come.
            if ($found === []) {
                break;
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * @param  array<string, string>  $query
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function get(ConnectorSession $session, string $path, array $query = []): array
    {
        return $this->json($this->send($session, 'GET', $path, $query));
    }

    /**
     * @param  array<string, list<int>>  $body
     * @param  array<string, string>  $query
     *
     * @throws ConnectorException
     */
    private function change(ConnectorSession $session, string $method, string $path, array $body, array $query = []): Response
    {
        return $this->outsideTheReport(fn (): Response => $this->send($session, $method, $path, $query, $body));
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, list<int>>|null  $body
     *
     * @throws ConnectorException
     */
    private function send(ConnectorSession $session, string $method, string $path, array $query = [], ?array $body = null): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client
            ->withHeaders(['X-Clickaine-API-Key' => (string) $session->get('api_key')])
            ->withQueryParameters($query)
            ->send($method, self::BASE.$path, $body === null ? [] : ['json' => $body]));
    }

    /** No limit is documented: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
