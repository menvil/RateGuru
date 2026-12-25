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
 * Kadam's advertiser API (https://partners.kadam.net/api-doc/, its file
 * 1.4.0): a token that doesn't end, everything in `{success, code, msg,
 * data}`, a refusal too, most often with HTTP 200 and `code` 0. A day's
 * spend is one report by campaign and site, in the time zone asked for: UTC.
 * A campaign is read by its ID; its countries are those of its bids, as
 * numbers named by `campaigns/options`. Sites are put on a campaign's
 * blacklist and taken off it, and read from the campaign.
 *
 * `/stats/extended` is left alone: what it answers isn't in the file, and an
 * account may not have it. Of the report the file shows a cell as an object
 * with its `value`, a grouping's too; the network's own client
 * (github.com/kadam-official/mcp-server) takes the value alone as well, and
 * so does this. That the campaign and the site come as their IDs is from the
 * help ("Campaign ID", "MacrosID"). Not documented: how many calls it takes.
 *
 * A dollar account only. Unverified until checked on a real token.
 */
final class KadamConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://partners.kadam.net/api/v1';

    /** Rows of a report asked for at a time; the network may give fewer. */
    private const int PAGE = 500;

    /** Pages a day may take before the answer is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** Sites a call blocks at most (SiteBlockRequest). */
    private const int SITES_A_CALL = 500;

    /** How a campaign takes the sites listed (`sites.mode`): all but those, or only those. */
    private const int SITES_EXCLUDED = 0;

    private const int SITES_INCLUDED = 1;

    /** What a campaign shows, by its `type` (CampaignType). */
    private const array FORMATS = [10 => 'Native', 20 => 'Banner', 30 => 'Push', 40 => 'Popunder', 70 => 'Video', 100 => 'In-page push'];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $profile = $this->data($this->get($session, '/me'));

        if (strtoupper(StrictAnswer::id($profile['currency'] ?? null)) !== 'USD') {
            throw new ConnectorException(TrafficConnectorFailure::Currency);
        }

        return new ConnectorAccount('Kadam account '.StrictAnswer::id($profile['id'] ?? null), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        $rows = [];
        $total = null;

        for ($page = 1; ; $page++) {
            $report = $this->report($session, $networkDay, $page);
            $found = StrictAnswer::rows($report['rows'] ?? null);
            $rows = [...$rows, ...array_map(fn (array $row): array => $this->spendRow($row, $networkDay), $found)];
            $total ??= is_array($report['total'] ?? null) ? self::cell($report['total'], 'finance_moneyOut') : null;

            if (count($rows) >= StrictAnswer::count($report['totalRows'] ?? null)) {
                break;
            }

            // Fewer rows than it says there are, and no more to come: a page is missing.
            if ($found === [] || $page === self::MOST_PAGES) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        // Rows without the total they are held to, or a total of rows that didn't come, are no report read whole: the day's figures stand.
        if ($rows === [] ? is_numeric($total) && (float) $total > 0 : ! is_numeric($total)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $sum = array_sum(array_map(fn (array $row): float => (float) $row['amount'], $rows));
        $closed = CarbonImmutable::parse($networkDay, ConnectorDescription::of(TrafficConnector::Kadam)->reportsIn)->addDay()->isPast();
        $tolerance = $closed ? 0.01 : max(0.01, $sum * 0.01);

        return new SpendDayReport(
            array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaignIds, true))),
            $rows === [] || abs((float) $total - $sum) <= $tolerance,
        );
    }

    /** Everything but the devices: they come as numbers, whose names aren't documented. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $found = [];

        foreach ($campaignIds as $id) {
            // A campaign the network doesn't know — deleted there, a typo, a forged click — is left out.
            try {
                $found[$id] = $this->details($session, $id);
            } catch (ConnectorException $exception) {
                if (! $this->unknownCampaign($exception)) {
                    throw $exception;
                }
            }
        }

        $codes = $found === [] ? [] : $this->countryCodes($session, StrictAnswer::count(reset($found)['type'] ?? null));
        $campaigns = [];

        foreach ($found as $id => $campaign) {
            // 0 is a price of a click and 2 of a thousand impressions (CampaignPaymentType); a CPA Target campaign names what a conversion may cost.
            $bidModel = match ($campaign['cpType'] ?? null) {
                0 => 'click',
                2 => 'cpm',
                default => null,
            };
            $bids = is_array($campaign['bids'] ?? null) ? array_filter($campaign['bids'], 'is_array') : [];
            $prices = array_unique(array_map(fn (array $bid): string => TrafficMoney::stored(StrictAnswer::amount($bid['bid'] ?? null), 6), $bidModel === null ? [] : $bids));
            // A campaign with other bids for other countries has no one bid to show.
            $bid = count($prices) === 1 ? reset($prices) : null;
            $budget = $campaign['dayMoneyLimit'] ?? null;

            $campaigns[] = new NetworkCampaign(
                id: (string) $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: $this->countries($bids, $codes),
                format: self::FORMATS[$campaign['type'] ?? 0] ?? null,
                bidModel: $bid === null ? null : $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                // 0 is no limit.
                dailyBudget: $budget === null ? null : TrafficMoney::stored(StrictAnswer::amount($budget), 2),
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
        $sites = $this->details($session, $campaignId)['sites'] ?? null;
        $mode = StrictAnswer::count(is_array($sites) ? $sites['mode'] ?? null : null);

        if ($mode === self::SITES_INCLUDED) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        if ($mode !== self::SITES_EXCLUDED || ! is_array($sites['list'] ?? null)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return new CampaignBlockList(array_values(array_map(StrictAnswer::id(...), $sites['list'])));
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // A site is a number from 1: anything else came with a click made up, would get the rest refused with it, and is not on the list read back.
        $add = array_values(preg_grep('/\A[1-9]\d*\z/', $add) ?: []);
        $send = fn (string $change): callable => fn (array $sites): callable => function () use ($session, $change, $campaignId, $sites): Response {
            $response = $this->post($session, '/stats/sites/'.$change, ['campaignIds' => [(int) $campaignId], 'zones' => array_map('intval', $sites)]);
            $this->data($response);

            return $response;
        };

        return [$this->eachInTurn([
            ...array_map($send('unblock'), array_chunk($remove, self::SITES_A_CALL)),
            ...array_map($send('block'), array_chunk($add, self::SITES_A_CALL)),
        ]), null];
    }

    /**
     * A page of a day's report, of every campaign of the account and not only
     * those asked about: an ID made up in a click never gets the day refused.
     * `filters.filters` has to be there, empty or not: without it the network
     * answers with an error of its own.
     *
     * @return array<mixed>
     */
    private function report(ConnectorSession $session, string $networkDay, int $page): array
    {
        $report = $this->data($this->post($session, '/custom-reports/data', [
            'groups' => ['time_day', 'advertiser_campaign', 'traffic_macros'],
            'metrics' => ['finance_moneyOut', 'traffic_views', 'traffic_clicks'],
            'filters' => ['dateFrom' => $networkDay, 'dateTo' => $networkDay, 'timezone' => 0, 'filters' => []],
            'sort' => ['advertiser_campaign' => 'asc', 'traffic_macros' => 'asc'],
            'page' => $page,
            'perPage' => self::PAGE,
        ]));

        // The first page given again for the second would be counted twice.
        return StrictAnswer::count($report['page'] ?? null) === $page ? $report : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * @param  array<mixed>  $row
     * @return array{campaign: string, site: string, zone: string, amount: string, clicks: int|null, impressions: int|null}
     */
    private function spendRow(array $row, string $networkDay): array
    {
        $campaign = StrictAnswer::id(self::cell($row, 'advertiser_campaign'));
        $site = StrictAnswer::id(self::cell($row, 'traffic_macros'));
        $views = self::cell($row, 'traffic_views');
        $clicks = self::cell($row, 'traffic_clicks');

        // A name where the ID is looked for would match no click.
        if (substr(StrictAnswer::id(self::cell($row, 'time_day')), 0, 10) !== $networkDay || ! ctype_digit($campaign) || ! ctype_digit($site)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return [
            'campaign' => $campaign,
            'site' => $site,
            'zone' => '',
            'amount' => StrictAnswer::amount(self::cell($row, 'finance_moneyOut')),
            // The file allows a count of nothing said.
            'clicks' => $clicks === null ? null : StrictAnswer::count($clicks),
            'impressions' => $views === null ? null : StrictAnswer::count($views),
        ];
    }

    /** @param  array<mixed>  $row */
    private static function cell(array $row, string $column): mixed
    {
        $cell = $row[$column] ?? null;

        return is_array($cell) ? $cell['value'] ?? null : $cell;
    }

    /**
     * Where a campaign is shown: the countries of its bids, one bid without
     * any being for every country. A number without a code leaves the list
     * unread, never shorter than it is.
     *
     * @param  array<array<mixed>>  $bids
     * @param  array<array-key, mixed>  $codes  by the network's number of the country
     * @return list<string>|null
     */
    private function countries(array $bids, array $codes): ?array
    {
        $listed = array_column($bids, 'countries');

        if ($listed === [] || count($listed) !== count($bids) || array_filter($listed, 'is_array') !== $listed) {
            return null;
        }

        if (in_array([], $listed, true)) {
            return [];
        }

        $countries = array_map(fn (mixed $id): string => is_int($id) ? strtoupper((string) ($codes[$id] ?? '')) : '', array_merge(...$listed));

        return in_array('', $countries, true) ? null : array_values(array_unique($countries));
    }

    /** @return array<array-key, mixed> the two-letter code of each country, by the network's number; the same whatever the type of campaign */
    private function countryCodes(ConnectorSession $session, int $type): array
    {
        return array_column(StrictAnswer::rows($this->data($this->get($session, '/campaigns/options?type='.$type))['countries'] ?? null), 'code', 'id');
    }

    /** @return array<mixed> */
    private function details(ConnectorSession $session, string $campaignId): array
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        return $this->data($this->get($session, '/campaigns/'.$campaignId));
    }

    /**
     * What an answer holds, or why it holds nothing: a refusal comes with
     * HTTP 200, its code in the answer or 0, a wrong token told by its words
     * alone.
     *
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function data(Response $response): array
    {
        $answer = $this->json($response);
        $success = $answer['success'] ?? null;

        if ($success === true && is_array($answer['data'] ?? null)) {
            return $answer['data'];
        }

        if ($success !== false) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse, $response->status());
        }

        $code = $answer['code'] ?? null;
        $code = is_int($code) && $code >= 400 && $code < 600 ? $code : $response->status();

        // Said of the token in words, whatever the code, it is not of the campaign asked for (unknownCampaign()).
        if (preg_match('/login required|invalid credentials/i', (string) json_encode($answer['msg'] ?? null)) === 1) {
            throw new ConnectorException(TrafficConnectorFailure::Auth, 401);
        }

        throw new ConnectorException(match (true) {
            in_array($code, [401, 403], true) => TrafficConnectorFailure::Auth,
            $code === 429 => TrafficConnectorFailure::RateLimited,
            $code >= 500 => TrafficConnectorFailure::Unavailable,
            default => TrafficConnectorFailure::Rejected,
        }, $code);
    }

    /**
     * How a campaign it doesn't have, or someone else's, is refused isn't
     * documented, and it may be with the same 200 as anything else: any
     * refusal to read one by its ID is taken for that. A token refused is
     * told apart, and the day's report has met it before.
     */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected || $exception->httpStatus === 403;
    }

    /** Its limit isn't published: a call a second. */
    private function pauseBetweenCalls(): int
    {
        return 1_000;
    }

    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_token'))->get(self::BASE.$path));
    }

    /** @param  array<string, mixed>  $body */
    private function post(ConnectorSession $session, string $path, array $body): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_token'))->post(self::BASE.$path, $body));
    }
}
