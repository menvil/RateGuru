<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * AdMaven's API for advertisers (https://advertisers.ad-maven.com/api/docs):
 * the key sent as a bearer token, everything under `message` of an answer. A
 * day in UTC is one report by campaign and sub-source — two breakdowns are
 * the most it takes — held to what a report by campaign alone says. Of a
 * sub-source, "123456_-1", the part before the first `_` is its source, a
 * site here, and the whole of it a zone (help, "What is Source Id / Sub
 * Source Id").
 *
 * Both are blocked by the campaign's own targeting. A list is one to block
 * only where `include` is false, and a change sent without it makes the list
 * one to allow: every change says it, and a list to allow is left alone. The
 * account's lists for all campaigns at once are neither read nor written.
 *
 * Every amount on the platform is in dollars (help, payment methods), and
 * the API names no currency, so none is checked. Not documented, and read the
 * likeliest way: that an answer about campaigns is a list of them under
 * `message`; that a campaign's list is answered as the account's is, `values`
 * and, unless it is empty, `include`. That `cost` is what the advertiser paid
 * is by its name, `revenue` standing beside it. Unverified until checked on a
 * real key.
 */
final class AdMavenConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://advertisers.ad-maven.com/api/public';

    /** A sub-source and its source: "600304_a", "123456_-1". */
    private const string SUB_SOURCE = '/\A(\d+)_[^\s,]+\z/';

    /** Entries a call takes one way or the other: those taken off go in the address. */
    private const int REFS_A_CALL = 100;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        StrictAnswer::amount(self::message($this->get($session, '/available_balance')));

        // The API doesn't say whose account the key opens.
        return new ConnectorAccount('AdMaven account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        // An ID that is no number names no campaign of the network (campaignBlockList()).
        $campaigns = array_values(array_filter($campaignIds, 'ctype_digit'));

        // Reports go back to the first day of last month: an older day — the first of the thirty before a connection made on 1 March — would get the whole turn refused.
        if ($networkDay < CarbonImmutable::now('UTC')->startOfMonth()->subMonth()->toDateString()) {
            return SpendDayReport::outOfReach();
        }

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        // By sub-source first: a day still going on may cost more by the second call, never less, and is then not taken for whole.
        $rows = [];

        foreach ($this->report($session, $networkDay, ['campaign_id', 'sub_source_id'], ['cost', 'redirects']) as $row) {
            $zone = StrictAnswer::id($row['sub_source_id'] ?? null);

            // A site no click names would leave the figure without its visits.
            if (preg_match(self::SUB_SOURCE, $zone, $named) !== 1) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $rows[self::campaignOf($row)][] = [
                'site' => $named[1],
                'zone' => $zone,
                'amount' => StrictAnswer::amount($row['cost'] ?? null),
                'clicks' => null,
                // A redirect is the page opened for one visitor, whatever the format: what is paid for, and what is meant to arrive.
                'impressions' => StrictAnswer::count($row['redirects'] ?? null),
            ];
        }

        $costs = [];

        foreach ($this->report($session, $networkDay, ['campaign_id'], ['cost']) as $row) {
            $costs[self::campaignOf($row)] = StrictAnswer::amount($row['cost'] ?? null);
        }

        return SpendDayReport::campaignByCampaign($campaigns, $costs, fn (string $id): array => $rows[$id] ?? []);
    }

    /** Everything but the devices: asking for every campaign at once takes five fields, and they would be a sixth. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    /** Every campaign of the account, not only those asked about: one made up in a click would get the others not found. */
    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $campaigns = [];

        foreach (StrictAnswer::rows(self::message($this->get($session, '/campaign', ['id' => 'all', 'fields' => 'name,ad_format,pricing_model,rates,caps']))) as $campaign) {
            $id = StrictAnswer::id($campaign['id'] ?? null);

            if (! in_array($id, $campaignIds, true)) {
                continue;
            }

            $rates = isset($campaign['rates']) ? StrictAnswer::rows($campaign['rates']) : [];
            // A Smart CPA or pure CPA campaign's bid is what a conversion may cost, not a visit.
            $bidModel = match ($campaign['pricing_model'] ?? null) {
                'cpm', 'smart cpm' => 'cpm',
                'cpc' => 'click',
                default => null,
            };
            $bid = $bidModel === null ? null : self::bidOf($rates);

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: self::countriesOf($rates),
                format: match ($campaign['ad_format'] ?? null) {
                    'pop' => 'Popunder',
                    'push' => 'Push',
                    'content_locker' => 'Content locker',
                    default => null,
                },
                bidModel: $bid === null ? null : $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                dailyBudget: isset($campaign['caps']) ? self::dailyBudgetOf(StrictAnswer::rows($campaign['caps'])) : null,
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
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $list = self::message($this->get($session, self::addressOf($level), ['id' => $campaignId]));
        $values = is_array($list) ? $list['values'] ?? null : null;
        $include = is_array($list) ? $list['include'] ?? null : null;

        if ($include === true) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        // What the list is for is said of one that holds something.
        if (! is_array($values) || ($values !== [] && $include !== false)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return new CampaignBlockList(array_values(array_map(StrictAnswer::id(...), $values)));
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // A site or zone written as none of the network's came with a click made up: it is not sent, and is not on the list read back. Taken off, "all" would be every one.
        $ours = fn (array $refs): array => array_values(preg_grep($level === TrafficBlockLevel::Site ? '/\A\d+\z/' : self::SUB_SOURCE, $refs) ?: []);
        $status = $this->byHalvesWhereRefused($ours($remove), fn (array $refs): Response => $this->send($session, 'DELETE', self::addressOf($level), ['id' => $campaignId, 'values' => implode(',', $refs)]), self::REFS_A_CALL);

        return [$this->byHalvesWhereRefused($ours($add), fn (array $refs): Response => $this->send($session, 'PUT', self::addressOf($level), ['mode' => 'add'], ['id' => (int) $campaignId, 'values' => $refs, 'include' => false]), self::REFS_A_CALL) ?? $status, null];
    }

    private static function addressOf(TrafficBlockLevel $level): string
    {
        return $level === TrafficBlockLevel::Site ? '/targeting/source_id' : '/targeting/sub_source_id';
    }

    /**
     * The rows of one day's report, of every campaign of the account: an ID
     * made up in a click never gets the day refused.
     *
     * @param  list<string>  $by  two at most
     * @param  list<string>  $columns
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function report(ConnectorSession $session, string $networkDay, array $by, array $columns): array
    {
        $report = self::message($this->send($session, 'POST', '/reports', [], ['filters' => ['from_date' => $networkDay, 'to_date' => $networkDay], 'group_by' => $by, 'columns' => $columns]));

        return StrictAnswer::rows(is_array($report) ? $report['rows'] ?? null : null);
    }

    /**
     * The campaign a row is of, by its number: a name in its place would match no click.
     *
     * @param  array<mixed>  $row
     *
     * @throws ConnectorException
     */
    private static function campaignOf(array $row): string
    {
        $id = StrictAnswer::id($row['campaign_id'] ?? null);

        return ctype_digit($id) ? $id : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * The one bid of a campaign, a push campaign having one for each kind of
     * push; nothing for one that bids otherwise by country or kind.
     *
     * @param  list<array<mixed>>  $rates
     */
    private static function bidOf(array $rates): ?string
    {
        $bids = array_filter([...array_column($rates, 'bid'), ...array_column($rates, 'in_page_bid')], fn (mixed $bid): bool => $bid !== null);
        $prices = array_unique(array_map(fn (mixed $bid): string => TrafficMoney::stored(StrictAnswer::amount($bid), 6), $bids));

        return count($prices) === 1 ? reset($prices) : null;
    }

    /**
     * Where a campaign is shown: the countries of its rates, one without any
     * being for every country. A code that isn't one leaves the list unread,
     * never shorter than it is.
     *
     * @param  list<array<mixed>>  $rates
     * @return list<string>|null
     */
    private static function countriesOf(array $rates): ?array
    {
        $listed = array_map(fn (array $rate): mixed => $rate['countries'] ?? [], $rates);

        if ($listed === [] || array_filter($listed, 'is_array') !== $listed) {
            return null;
        }

        if (in_array([], $listed, true)) {
            return [];
        }

        $countries = array_map(fn (mixed $code): string => is_string($code) ? strtoupper($code) : '', array_merge(...$listed));

        return preg_grep('/\A[A-Z]{2}\z/', $countries) === $countries ? array_values(array_unique($countries)) : null;
    }

    /**
     * Nought where none of the campaign's caps is one.
     *
     * @param  list<array<mixed>>  $caps
     */
    private static function dailyBudgetOf(array $caps): string
    {
        foreach ($caps as $cap) {
            if (($cap['type'] ?? null) === 'budget' && ($cap['period'] ?? null) === 'daily' && isset($cap['value'])) {
                return TrafficMoney::stored(StrictAnswer::amount($cap['value']), 2);
            }
        }

        return '0';
    }

    /**
     * Asked for by nothing but its number, so a refusal that isn't of the key
     * is of the campaign. A 403 may be another account's, named by a forged
     * click: a key that lost its rights is told by the spend, read first.
     */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected || $exception->httpStatus === 403;
    }

    /**
     * What an answer holds.
     *
     * @throws ConnectorException
     */
    private static function message(Response $response): mixed
    {
        $answer = $response->json();

        return is_array($answer) && array_key_exists('message', $answer) ? $answer['message'] : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse, $response->status());
    }

    /** 600 calls a minute: five a second leave half of them. */
    private function pauseBetweenCalls(): int
    {
        return 200;
    }

    /**
     * @param  array<string, string>  $query
     *
     * @throws ConnectorException
     */
    private function get(ConnectorSession $session, string $path, array $query = []): Response
    {
        return $this->send($session, 'GET', $path, $query);
    }

    /**
     * A call it didn't refuse: every refusal is `{"type":"error","message":…}`,
     * and one sent with HTTP 200 is one all the same.
     *
     * @param  array<string, string>  $query
     * @param  array<string, mixed>|null  $body
     *
     * @throws ConnectorException
     */
    private function send(ConnectorSession $session, string $method, string $path, array $query = [], ?array $body = null): Response
    {
        $response = $this->call(fn (PendingRequest $client): Response => $client
            ->withToken((string) $session->get('api_key'))
            ->withQueryParameters($query)
            ->send($method, self::BASE.$path, $body === null ? [] : ['json' => $body]));

        if ($response->json('type') === 'error') {
            $said = $response->json('message');

            throw new ConnectorException(is_string($said) && preg_match('/token|api.?key|authori[sz]/i', $said) === 1 ? TrafficConnectorFailure::Auth : TrafficConnectorFailure::Rejected, $response->status());
        }

        return $response;
    }
}
