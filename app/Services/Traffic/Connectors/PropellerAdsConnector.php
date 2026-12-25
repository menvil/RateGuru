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
 * PropellerAds' API for advertisers
 * (https://ssp-api.propellerads.com/v5/docs/, its file 5.0): a bearer token
 * that doesn't end. A day's spend is one report by campaign and zone, in the
 * time zone asked for: UTC. Campaigns come many at a time, and so do their
 * rates, which hold their countries.
 *
 * Zones are put on a campaign's list of forbidden ones as they are, and taken
 * off it by sending the list whole. A campaign with a list of allowed ones is
 * left alone.
 *
 * The file doesn't list the fields a report is grouped by among a row's:
 * `zone_id` is from clients that ran on live accounts
 * (github.com/fenjo26/Orbitra.link, October 2026), as is `money` for what a
 * row cost, with more decimals than `spent`. Nor does it say whether VAT is in
 * `money`, which is taken for the price alone, as `spent` is, nor how many
 * calls it takes a minute.
 *
 * Dollars: the file says its rates are in them, and nothing of another
 * currency. Unverified until checked on a real token.
 */
final class PropellerAdsConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://ssp-api.propellerads.com/v5';

    /** The most rows a page of the report may have. */
    private const int PAGE = 20_000;

    /** Pages an answer may take before it is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** Campaigns asked about in one call, the most whose rates come together. */
    private const int CAMPAIGNS_A_CALL = 100;

    /** Zones a campaign may forbid. */
    private const int MOST_ZONES = 5_000;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $this->report($session, CarbonImmutable::now(ConnectorDescription::of(TrafficConnector::PropellerAds)->reportsIn)->toDateString(), 1);

        // The API doesn't say whose account the token opens.
        return new ConnectorAccount('PropellerAds account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        // An ID that is no number names no campaign of the network (zones()).
        $campaigns = array_values(array_filter($campaignIds, 'ctype_digit'));

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $rows = [];

        for ($page = 1; ; $page++) {
            $answer = $this->report($session, $networkDay, $page);
            $found = StrictAnswer::rows($answer['items'] ?? null);
            $rows = [...$rows, ...array_map(fn (array $row): array => [
                'campaign' => StrictAnswer::id($row['campaign_id'] ?? null),
                'site' => '',
                'zone' => StrictAnswer::id($row['zone_id'] ?? null),
                'amount' => StrictAnswer::amount($row['money'] ?? null),
                'clicks' => StrictAnswer::count($row['clicks'] ?? null),
                'impressions' => StrictAnswer::count($row['impressions'] ?? null),
            ], $found)];

            if (count($rows) >= StrictAnswer::count($answer['total_items'] ?? null)) {
                break;
            }

            // Fewer rows than it says there are, and no more to come: a page is missing.
            if ($found === [] || $page === self::MOST_PAGES) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        $total = is_array($answer['totals'] ?? null) ? $answer['totals']['money'] ?? null : null;
        $sum = array_sum(array_map(fn (array $row): float => (float) $row['amount'], $rows));

        return new SpendDayReport(
            array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaigns, true))),
            $rows === [] || abs((float) StrictAnswer::amount($total) - $sum) <= 0.01,
        );
    }

    /** Not the format, which comes as a number whose meaning isn't documented, nor the devices, read of each campaign by a call of its own. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Format, TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        // What is no campaign's number came with a click made up, and would get the others refused with it.
        $ids = array_filter($campaignIds, fn (string $id): bool => ctype_digit($id) && strlen($id) <= 10);
        $campaigns = [];

        foreach (array_chunk($ids, self::CAMPAIGNS_A_CALL) as $asked) {
            // The network answers with those it has.
            $found = $this->listed($session, '/adv/campaigns?id[]='.implode('&id[]=', $asked));

            if ($found === []) {
                continue;
            }

            $rates = [];

            foreach ($this->listed($session, '/adv/campaigns/rates/?only_active=1&campaign_ids[]='.implode('&campaign_ids[]=', array_map(fn (array $campaign): string => StrictAnswer::id($campaign['id'] ?? null), $found))) as $rate) {
                $rates[StrictAnswer::id($rate['campaign_id'] ?? null)][] = $rate;
            }

            foreach ($found as $campaign) {
                $id = StrictAnswer::id($campaign['id'] ?? null);
                // The CPA Goal ones aim at the price of a conversion.
                $bidModel = match ($campaign['rate_model'] ?? null) {
                    'cpm', 'scpm' => 'cpm',
                    'cpc', 'scpc' => 'click',
                    default => null,
                };
                $bids = $bidModel === null ? [] : array_unique(array_map(fn (array $rate): string => TrafficMoney::stored(StrictAnswer::amount($rate['amount'] ?? null), 6), $rates[$id] ?? []));
                // A campaign with other rates for other countries has no one bid to show.
                $bid = count($bids) === 1 ? reset($bids) : null;

                $campaigns[] = new NetworkCampaign(
                    id: $id,
                    name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                    countries: self::countries($rates[$id] ?? []),
                    bidModel: $bid === null ? null : $bidModel,
                    bidMobile: $bid,
                    bidDesktop: $bid,
                    // Null is no limit.
                    dailyBudget: TrafficMoney::stored(StrictAnswer::amount($campaign['limit_daily_amount'] ?? 0), 2),
                );
            }
        }

        return $campaigns;
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Zone];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        if ($this->zones($session, $campaignId, 'include') !== []) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return new CampaignBlockList($this->zones($session, $campaignId, 'exclude'));
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // What is no zone's number came with a click made up, and would get the rest refused with it.
        $add = array_values(array_filter($add, fn (string $ref): bool => ctype_digit($ref) && strlen($ref) <= 10 && (int) $ref >= 1));

        if ($add === [] && $remove === []) {
            return [null, $list->refs];
        }

        // Added as they are; taken off only by sending the list whole.
        $whole = $this->rewritten($list, $add, $remove, self::MOST_ZONES);
        [$method, $zones] = $remove === [] ? ['PATCH', $add] : ['PUT', $whole];
        // A campaign archived there refuses a change with HTTP 403, as a token refused is.
        $response = $this->outsideTheReport(fn (): Response => $this->call(fn (PendingRequest $client): Response => $client
            ->withToken((string) $session->get('api_token'))
            ->send($method, self::BASE."/adv/campaigns/{$campaignId}/targeting/exclude/zone", ['json' => ['zone' => $zones]])));

        // It answers with a list, without saying whether it is the campaign's whole one.
        return [$response->status(), null];
    }

    /**
     * A page of the day's report, of every campaign of the account: an ID made
     * up in a click never gets the day refused. Its days are EST ones unless
     * it is asked for others.
     *
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function report(ConnectorSession $session, string $networkDay, int $page): array
    {
        return $this->json($this->get($session, '/adv/statistics?group_by[]=campaign_id&group_by[]=zone_id&'.http_build_query([
            'day_from' => $networkDay.' 00:00:00',
            'day_to' => $networkDay.' 23:59:59',
            'tz' => '+0000',
            'per_page' => self::PAGE,
            'page' => $page,
        ])));
    }

    /**
     * Every page of a list.
     *
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function listed(ConnectorSession $session, string $path): array
    {
        $rows = [];

        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $answer = $this->json($this->get($session, "{$path}&page={$page}"));
            $rows = [...$rows, ...StrictAnswer::rows($answer['result'] ?? null)];

            if ($page >= StrictAnswer::count(is_array($answer['meta'] ?? null) ? $answer['meta']['total_pages'] ?? null : null)) {
                return $rows;
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * The zones a campaign allows or forbids.
     *
     * @param  'include'|'exclude'  $list
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function zones(ConnectorSession $session, string $campaignId, string $list): array
    {
        $zones = $this->json($this->outsideTheReport(fn (): Response => $this->get($session, "/adv/campaigns/{$campaignId}/targeting/{$list}/zone")))['zone'] ?? null;

        return is_array($zones) ? array_values(array_map(StrictAnswer::id(...), $zones)) : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /** One the account doesn't have: the file names no 404, only the 400 of an ID it doesn't take, and one closed to the token is no campaign of its own. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return in_array($exception->httpStatus, [400, 403, 404], true);
    }

    /**
     * Where a campaign is shown: the countries it has a rate for.
     *
     * @param  list<array<mixed>>  $rates
     * @return list<string>|null
     */
    private static function countries(array $rates): ?array
    {
        $codes = [];

        foreach ($rates as $rate) {
            foreach (is_array($rate['countries'] ?? null) ? $rate['countries'] : [null] as $code) {
                $codes[] = is_string($code) ? strtoupper($code) : '';
            }
        }

        $codes = array_values(array_unique($codes));

        return $codes === [] || preg_grep('/\A[A-Z]{2}\z/', $codes) !== $codes ? null : $codes;
    }

    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_token'))->get(self::BASE.$path));
    }

    /** It has a limit a minute and writes no number: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
