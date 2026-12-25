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
 * Galaksion's API (https://ssp2-api.galaksion.com/api/v1/doc, its file
 * 1.0.0): a key made in the account, in a header; the token a login gives
 * ends with the next login. A day's spend is one report by campaign and
 * zone. A campaign is read by its ID, with its rates, its limits and the
 * zones it lists, to exclude or to allow.
 *
 * A campaign is changed by an edit of the fields sent, its name always one
 * of them. The zones go with whatever else narrows it that the edit takes
 * (EDITED_TARGETING), as it was read, so that no reading of a field left
 * out can open the campaign wider.
 *
 * The file doesn't show a row of the report, nor that it wants the hours of
 * a day and an order: those are from a client that ran on a live account
 * (github.com/fenjo26/Orbitra.link, October 2026). The time zone of its days
 * is written nowhere, and UTC is a guess.
 *
 * Dollars: its terms count deposits and refunds in them, and the API names
 * no currency. Unverified until checked on a real key.
 */
final class GalaksionConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://ssp2-api.galaksion.com/api/v1';

    /** Rows of a day's report asked for at a time. */
    private const int PAGE = 10_000;

    /** Pages a day may take: it gives 70 reports an hour. */
    private const int MOST_PAGES = 5;

    /** What a campaign shows, by its `format`. */
    private const array FORMATS = [
        'pops' => 'Popunder', 'direct' => 'Direct click', 'native' => 'Native', 'push_up' => 'Push-up', 'push_notification' => 'Push', 'onpage' => 'On-page notification',
        'site_button' => 'Site button', 'interstitial' => 'Interstitial', 'shufflebox' => 'Shuffle box',
    ];

    /** What else than its zones narrows a campaign and can be sent in an edit of it (PartialTargetingDto). */
    private const array EDITED_TARGETING = [
        'isps', 'ispsExclude', 'regions', 'regionsExclude', 'cities', 'citiesExclude', 'ipLists', 'ipListsExclude', 'connections', 'topVerticals', 'trafficQualityPresets',
        'videoRenderers', 'customVideoRenderers', 'videoRenderersMac', 'customVideoRenderersMac',
    ];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        StrictAnswer::amount($this->json($this->get($session, '/advertiser/balance'))['balance'] ?? null);

        // The API doesn't say whose account the key opens.
        return new ConnectorAccount('Galaksion account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        // An ID that is no number names no campaign of the network (campaign()).
        $campaigns = array_values(array_filter($campaignIds, 'ctype_digit'));

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $rows = [];

        for ($page = 0; ; $page++) {
            // Of every campaign of the account, which the report can't be narrowed by.
            $report = $this->json($this->get($session, '/advertiser/statistics?'.http_build_query([
                'dateFrom' => $networkDay.' 00:00:00',
                'dateTo' => $networkDay.' 23:59:59',
                'groupBy' => ['campaign', 'zone'],
                'orderBy' => ['field' => 'money', 'direction' => 'desc'],
                'limit' => self::PAGE,
                'offset' => $page * self::PAGE,
            ])));
            $found = StrictAnswer::rows($report['rows'] ?? null);

            foreach ($found as $row) {
                $campaign = StrictAnswer::id($row['campaignId'] ?? null);
                $zone = StrictAnswer::id($row['zone'] ?? null);
                // By what it is of: rows that cost the same may change places from page to page, and come twice.
                $rows["{$campaign}|{$zone}"] = [
                    'campaign' => $campaign,
                    'site' => '',
                    'zone' => $zone,
                    'amount' => StrictAnswer::amount($row['money'] ?? null),
                    'clicks' => StrictAnswer::count($row['clicks'] ?? null),
                    'impressions' => StrictAnswer::count($row['impressions'] ?? null),
                ];
            }

            $total = StrictAnswer::count($report['countTotal'] ?? null);

            if (count($rows) >= $total || count($found) < self::PAGE || $page + 1 === self::MOST_PAGES) {
                break;
            }
        }

        return new SpendDayReport(
            array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaigns, true))),
            count($rows) === $total,
        );
    }

    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::cases();
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $today = CarbonImmutable::now(ConnectorDescription::of(TrafficConnector::Galaksion)->reportsIn)->toDateString();
        $campaigns = [];

        foreach ($campaignIds as $id) {
            // A campaign the network doesn't know — deleted there, a typo, a forged click — or doesn't show here is left out.
            try {
                $campaign = $this->campaign($session, $id);
            } catch (ConnectorException $exception) {
                if ($this->unknownCampaign($exception)) {
                    continue;
                }

                throw $exception;
            }

            // The rates in force today: the ones that ended are listed too.
            $rates = array_filter(StrictAnswer::rows($campaign['rates'] ?? null), fn (array $rate): bool => substr(StrictAnswer::id($rate['dateFrom'] ?? null), 0, 10) <= $today && substr(StrictAnswer::id($rate['dateTo'] ?? null), 0, 10) >= $today);
            // Those of a CPA campaign aim at the price of a conversion; what a CPV rate is the price of isn't said.
            $bidModel = match ($campaign['businessModel'] ?? null) {
                'CPM', 'SCPM' => 'cpm',
                'CPC', 'SCPC' => 'click',
                default => null,
            };
            $bids = $bidModel === null ? [] : array_unique(array_map(fn (array $rate): string => TrafficMoney::stored(StrictAnswer::amount($rate['price'] ?? null), 6), $rates));
            // A campaign with other rates for other countries has no one bid to show.
            $bid = count($bids) === 1 ? reset($bids) : null;
            $format = $campaign['format'] ?? null;
            $platform = $campaign['targeting']['platform'] ?? null;
            $limits = is_array($campaign['limits'] ?? null) ? $campaign['limits'] : [];

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: self::countries($rates),
                devices: in_array($platform, ['desktop', 'mobile'], true) ? [$platform] : null,
                format: is_string($format) ? self::FORMATS[$format] ?? $format : null,
                bidModel: $bid === null ? null : $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                // Null is no limit.
                dailyBudget: TrafficMoney::stored(StrictAnswer::amount($limits['dailyRevenue'] ?? 0), 2),
            );
        }

        return $campaigns;
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Zone];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        $campaign = $this->campaign($session, $campaignId);
        $zones = $campaign['targeting']['zoneLimitations'] ?? null;

        if (! is_array($zones)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        // One list for either: to exclude, or, unless it says so, to allow.
        if ($zones !== [] && ($campaign['targeting']['zoneLimitationsExclude'] ?? false) !== true) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return new CampaignBlockList(array_values(array_map(StrictAnswer::id(...), $zones)), $campaign);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // What is no zone's number came with a click made up, and would get the whole edit refused.
        $add = array_values(array_filter($add, fn (string $ref): bool => ctype_digit($ref) && strlen($ref) <= 10 && (int) $ref >= 1 && (int) $ref <= 2_147_483_647));

        if ($add === [] && $remove === []) {
            return [null, $list->refs];
        }

        $campaign = $list->from;
        $narrowed = array_filter(array_intersect_key($campaign['targeting'], array_flip(self::EDITED_TARGETING)), fn (mixed $value): bool => ! in_array($value, [null, [], false], true));

        $response = $this->call(fn (PendingRequest $client): Response => $client
            ->withHeader('X-Auth-Token', (string) $session->get('api_key'))
            ->patch(self::BASE.'/advertiser/campaigns/'.$campaignId, [
                'id' => (int) $campaignId,
                'name' => StrictAnswer::id($campaign['name'] ?? null),
                'targeting' => [
                    // Asked for even when a campaign names none.
                    'isps' => [],
                    ...$narrowed,
                    'zoneLimitations' => array_map('intval', $this->rewritten($list, $add, $remove)),
                    'zoneLimitationsExclude' => true,
                ],
            ]));

        // HTTP 204, with nothing in it: the list is read back.
        return [$response->status(), null];
    }

    /**
     * A campaign with everything it is set to.
     *
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function campaign(ConnectorSession $session, string $campaignId): array
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $campaign = $this->json($this->get($session, '/advertiser/campaigns/'.$campaignId));

        if (StrictAnswer::id($campaign['id'] ?? null) !== $campaignId || ! is_array($campaign['targeting'] ?? null)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return $campaign;
    }

    /** One the account doesn't have is answered with HTTP 404, and one of a format or a price the API doesn't show with 400. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return in_array($exception->httpStatus, [400, 404], true);
    }

    /**
     * Where a campaign is shown: the countries of its rates, one without any
     * being for every country.
     *
     * @param  array<array<mixed>>  $rates
     * @return list<string>|null
     */
    private static function countries(array $rates): ?array
    {
        $of = array_map(fn (array $rate): mixed => $rate['geo'] ?? [], $rates);

        if ($of === [] || array_filter($of, 'is_array') !== $of) {
            return null;
        }

        if (in_array([], $of, true)) {
            return [];
        }

        $codes = array_values(array_unique(array_map(fn (mixed $code): string => is_string($code) ? strtoupper($code) : '', array_merge(...array_values($of)))));

        return preg_grep('/\A[A-Z]{2}\z/', $codes) === $codes ? $codes : null;
    }

    /** A GET without a JSON content type is refused, before its key is looked at. */
    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client->contentType('application/json')->withHeader('X-Auth-Token', (string) $session->get('api_key'))->get(self::BASE.$path));
    }

    /** Campaigns asked for too often are refused, how often isn't written: five calls in ten seconds, as it allows elsewhere. */
    private function pauseBetweenCalls(): int
    {
        return 2_000;
    }
}
