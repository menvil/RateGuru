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
 * Adsterra's API for advertisers
 * (https://docs.adsterratools.com/public/v3/partners-api): the token in a
 * header, one good at a time. A day's spend is one report by campaign and
 * placement, in GMT; every campaign of the account comes in one answer. A
 * placement is a zone here: the only place the report counts by and the only
 * one a campaign blocks. It is added to the blacklist and taken off it, never
 * on a campaign with a whitelist, which shows on its placements alone.
 *
 * A placement is a number, or 32 letters and digits for a campaign on traffic
 * resold by others, whose empty blacklist reads as null, not as `[]`. Two
 * things the documentation leaves unsaid are taken for likely: that a report
 * by several groups names each of them in its rows, as one by a single group
 * does, and that a campaign's prices name every country it is shown in.
 *
 * Dollars: an account's balance is kept in them whatever it was paid with
 * (help-advertisers.adsterra.com, "What currency can I use to top up my
 * account?"). Unverified until checked on a real token.
 */
final class AdsterraConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://api3.adsterratools.com/advertiser';

    /** What a campaign shows, by its code, where the API's own examples tell which it is. */
    private const array FORMATS = ['pu' => 'Popunder', 'nv' => 'Native banner'];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        StrictAnswer::amount($this->json($this->get($session, '/balance.json'))['item'] ?? null);

        // The API doesn't say whose account the token opens.
        return new ConnectorAccount('Adsterra account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        // An ID that is no number names no campaign of the network (campaignBlockList()).
        if (array_filter($campaignIds, 'ctype_digit') === []) {
            return new SpendDayReport([], true);
        }

        $report = $this->json($this->get($session, "/stats.json?start_date={$networkDay}&finish_date={$networkDay}&group_by[]=date&group_by[]=campaign&group_by[]=placement"));

        // Days of another zone would be filed under the wrong ones.
        if (($report['timezone'] ?? null) !== 'GMT+00:00') {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $rows = array_map(function (array $row) use ($networkDay): array {
            if (substr(StrictAnswer::id($row['date'] ?? null), 0, 10) !== $networkDay) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            return [
                'campaign' => StrictAnswer::id($row['campaign'] ?? null),
                'site' => '',
                'zone' => StrictAnswer::id($row['placement'] ?? null),
                'amount' => StrictAnswer::amount($row['spent'] ?? null),
                'clicks' => StrictAnswer::count($row['clicks'] ?? null),
                'impressions' => StrictAnswer::count($row['impressions'] ?? null),
            ];
        }, StrictAnswer::rows($report['items'] ?? null));

        $said = StrictAnswer::count($report['itemCount'] ?? null);

        // Rows it counts and doesn't give are no day without spend.
        if ($rows === [] && $said > 0) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        // Whole once every row came and the statistics were last brought up to date after the day was over.
        return new SpendDayReport($rows, $said === count($rows)
            && StrictAnswer::id($report['dbLastUpdateTime'] ?? null) >= CarbonImmutable::parse($networkDay)->addDay()->toDateTimeString());
    }

    /** Everything but the devices: they can be set, not read. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        // Without a limit every campaign of the account is on the one page; one it doesn't know is not there.
        foreach (StrictAnswer::rows($this->json($this->get($session, '/campaigns.json'))['items'] ?? null) as $campaign) {
            $id = StrictAnswer::id($campaign['id'] ?? null);

            if (! in_array($id, $campaignIds, true)) {
                continue;
            }

            $bidModel = match ($campaign['pricing_type'] ?? null) {
                'CPM' => 'cpm',
                'CPC' => 'click',
                default => null,
            };
            $prices = StrictAnswer::rows($campaign['pricing_settings'] ?? []);
            $bids = array_unique(array_map(fn (array $price): string => TrafficMoney::stored(StrictAnswer::amount($price['price'] ?? null), 6), $bidModel === null ? [] : $prices));
            // A campaign with other prices for other countries has no one bid to show.
            $bid = count($bids) === 1 ? reset($bids) : null;
            $format = $campaign['format'] ?? null;

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['alias']) ? (string) $campaign['alias'] : null,
                countries: self::countries($prices),
                format: is_string($format) ? self::FORMATS[$format] ?? $format : null,
                bidModel: $bid === null ? null : $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                // 0 is no limit.
                dailyBudget: StrictAnswer::dailyBudget($campaign, 'daily_budget_limit'),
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
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        if ($this->placements($session, $campaignId, 'whitelist') !== []) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return new CampaignBlockList($this->placements($session, $campaignId, 'blacklist'));
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        $calls = [];

        foreach (['/linking/blacklist/delete.json' => $remove, '/linking/blacklist.json' => $add] as $path => $refs) {
            // What is neither a number the API takes nor 32 letters and digits came with a click made up, and would get the rest refused with it.
            $numbers = array_map('intval', array_filter($refs, fn (string $ref): bool => ctype_digit($ref) && strlen($ref) <= 10 && (int) $ref > 1 && (int) $ref < 2_147_483_647));
            $hashes = preg_grep('/\A(?=.*[a-z])[a-z0-9]{32}\z/i', $refs) ?: [];

            // A campaign takes placements of one kind: those of the other go in a call of their own, and are refused alone.
            foreach (array_filter([array_values($numbers), array_values($hashes)]) as $placements) {
                $calls[] = fn (): Response => $this->call(fn (PendingRequest $client): Response => $client
                    ->withHeader('X-API-Key', (string) $session->get('api_token'))
                    ->post(self::BASE.$path, ['campaign_ids' => [(int) $campaignId], 'placement_ids' => $placements]));
            }
        }

        return [$this->eachInTurn($calls), null];
    }

    /**
     * A campaign's blacklist or whitelist: `placement_ids`, null for a
     * campaign on resold traffic with none, or a bare `[]` for any other.
     *
     * @param  'blacklist'|'whitelist'  $list
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function placements(ConnectorSession $session, string $campaignId, string $list): array
    {
        $answer = $this->json($this->get($session, "/campaign/{$campaignId}/linking/{$list}.json"));
        $placements = $answer === [] || array_key_exists('placement_ids', $answer) ? $answer['placement_ids'] ?? [] : null;

        if (! is_array($placements)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return array_values(array_map(StrictAnswer::id(...), $placements));
    }

    /**
     * Where a campaign is shown: the countries it has a price for, one for
     * all the others (`GLOBAL`) being for every country. A price without its
     * country leaves the list unread, never shorter than it is.
     *
     * @param  list<array<mixed>>  $prices
     * @return list<string>|null
     */
    private static function countries(array $prices): ?array
    {
        $codes = array_map(fn (array $price): string => strtoupper((string) ($price['country_code'] ?? '')), $prices);

        return match (true) {
            in_array('GLOBAL', $codes, true) => [],
            $codes === [], preg_grep('/\A[A-Z]{2}\z/', $codes) !== $codes => null,
            // The API's own example writes the United Kingdom so.
            default => array_map(fn (string $code): string => $code === 'UK' ? 'GB' : $code, $codes),
        };
    }

    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client->withHeader('X-API-Key', (string) $session->get('api_token'))->get(self::BASE.$path));
    }

    /** 1200 calls a minute. */
    private function pauseBetweenCalls(): int
    {
        return 100;
    }
}
