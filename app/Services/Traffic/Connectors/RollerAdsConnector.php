<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * RollerAds' API (https://api.rollerads.com/v2/docs, its file 2.0): a token
 * in a header, good until it is changed. A day's spend is one report by
 * campaign and zone, in the time zone asked for: UTC.
 *
 * What it calls a feed is a site here. The report by campaign knows zones
 * alone, and a campaign blocks both, a list each of what to allow and what
 * to deny (`targetings`, where feeds go by `account`). Whether a list sent
 * takes the place of the one there or is put beside it isn't said: it is
 * sent whole, which blocks the same either way, and one let go is judged by
 * the list read back.
 *
 * Not documented either, and taken for likely: that `timezone` takes "UTC",
 * that `countryType` is true for the countries a campaign is shown in, what
 * its devices are called beside "mobile", and how a campaign the account
 * doesn't have is refused.
 *
 * A dollar account only: its terms know no other, and the account says it.
 * Unverified until checked on a real token.
 */
final class RollerAdsConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://api.rollerads.com/v2';

    /** The most rows an answer may have: a day comes in one. */
    private const int MOST_ROWS = 100_500;

    /** The greatest ID of a feed or a zone the API takes. */
    private const int GREATEST_ID = 4_294_967_295;

    /** What a campaign shows, by its `format_id`. */
    private const array FORMATS = [1 => 'Push', 2 => 'Popunder', 3 => 'In-page push', 4 => 'Native', 7 => 'Direct click'];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $who = $this->json($this->get($session, '/whoami'));

        // A token it doesn't know is answered with HTTP 200, and this.
        if (($who['is_logged_in'] ?? null) === false) {
            throw new ConnectorException(TrafficConnectorFailure::Auth);
        }

        $account = is_array($who['account'] ?? null) ? $who['account'] : [];

        if (strtoupper(StrictAnswer::id($account['account_currency'] ?? null)) !== 'USD') {
            throw new ConnectorException(TrafficConnectorFailure::Currency);
        }

        return new ConnectorAccount('RollerAds account '.StrictAnswer::id($account['account_id'] ?? null), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        // An ID that is no number names no campaign of the network (campaign()).
        $campaigns = array_values(array_filter($campaignIds, 'ctype_digit'));

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        // Of every campaign of the account: an ID made up in a click never gets the day refused.
        $report = $this->json($this->get($session, '/statistics/adv?'.http_build_query([
            'group' => 'campaign-zone',
            'filters' => ['ts' => "bw|{$networkDay} 00:00:00;{$networkDay} 23:59:59"],
            'timezone' => 'UTC',
            'limit' => self::MOST_ROWS,
            'page' => 1,
        ])));

        $rows = array_map(fn (array $row): array => [
            'campaign' => StrictAnswer::id($row['campaign_id'] ?? null),
            'site' => '',
            'zone' => StrictAnswer::id($row['zone_id'] ?? null),
            'amount' => StrictAnswer::amount($row['amt_imoney'] ?? null),
            'clicks' => StrictAnswer::count($row['cnt_click'] ?? null),
            'impressions' => StrictAnswer::count($row['cnt_impression'] ?? null),
        ], StrictAnswer::rows($report['rows'] ?? null));

        return new SpendDayReport(
            array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaigns, true))),
            StrictAnswer::count($report['rows_count'] ?? null) === count($rows),
        );
    }

    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::cases();
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        // Only those the account has are asked for, one by one.
        $listed = array_map(fn (array $campaign): string => StrictAnswer::id($campaign['campaign_id'] ?? null), StrictAnswer::rows($this->json($this->get($session, '/campaigns/list'))));
        $known = array_values(array_intersect($campaignIds, $listed));
        $codes = $known === [] ? [] : $this->countryCodes($session);
        $campaigns = [];

        foreach ($known as $id) {
            $campaign = $this->campaign($session, $id);
            // By the click (CPC, SmartCPC, both of them on direct clicks too) or by the thousand impressions (CPM, SmartCPM); the CPA Goal ones aim at the price of a conversion.
            $bidModel = match ($campaign['bid_model_id'] ?? null) {
                1, 5, 9, 10 => 'click',
                2, 6 => 'cpm',
                default => null,
            };
            $bid = $bidModel === null || ! isset($campaign['campaign_bid']) ? null : TrafficMoney::stored(StrictAnswer::amount($campaign['campaign_bid']), 6);
            // What it may spend a day, not what it spent.

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['campaign_title']) ? (string) $campaign['campaign_title'] : null,
                countries: self::countries(self::targeting($campaign, 'geo'), $codes),
                devices: self::devices(self::targeting($campaign, 'device')),
                format: self::FORMATS[$campaign['format_id'] ?? 0] ?? null,
                bidModel: $bid === null ? null : $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                // 0 is no limit.
                dailyBudget: StrictAnswer::dailyBudget($campaign, 'campaign_spent_day'),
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
        // A campaign with no such targeting blocks nothing by it, and so does one that names what it does by default (`def`) alone.
        $value = self::targeting($this->campaign($session, $campaignId), $level === TrafficBlockLevel::Site ? 'account' : 'zone') ?? ['def' => true];
        // A list that isn't there is none; one that is, and is no list, wasn't read.
        ['allow' => $allowed, 'deny' => $denied] = $value + ['allow' => [], 'deny' => []];

        if (! is_array($allowed) || ! is_array($denied) || array_intersect_key($value, ['allow' => true, 'def' => true, 'deny' => true]) === []) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        if ($allowed !== []) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return new CampaignBlockList(array_values(array_map(StrictAnswer::id(...), $denied)));
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // What is no number the API takes came with a click made up, and would get the whole list refused.
        $add = array_values(array_filter($add, fn (string $ref): bool => ctype_digit($ref) && strlen($ref) <= 10 && (int) $ref >= 1 && (int) $ref <= self::GREATEST_ID));

        if ($add === [] && $remove === []) {
            return [null, $list->refs];
        }

        $type = $level === TrafficBlockLevel::Site ? 'feed' : 'zone';
        $denied = array_map('intval', $this->rewritten($list, $add, $remove));
        $response = $this->outsideTheReport(fn (): Response => $this->call(fn (PendingRequest $client): Response => $client
            ->withHeaders(self::headers($session))
            ->post(self::BASE."/campaigns/{$campaignId}/{$type}", ['allow' => [], 'deny' => $denied])));

        // It answers with a list, without saying whether it is the campaign's whole one.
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

        $campaign = $this->json($this->outsideTheReport(fn (): Response => $this->get($session, '/campaigns/'.$campaignId)));

        if (StrictAnswer::id($campaign['campaign_id'] ?? null) !== $campaignId || ! is_array($campaign['targetings'] ?? null)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return $campaign;
    }

    /**
     * What a campaign is narrowed by, null where it isn't.
     *
     * @param  array<mixed>  $campaign
     * @return array<mixed>|null
     *
     * @throws ConnectorException
     */
    private static function targeting(array $campaign, string $type): ?array
    {
        $targeting = $campaign['targetings'][$type] ?? null;

        if ($targeting === null) {
            return null;
        }

        return is_array($targeting) && is_array($targeting['targeting_value'] ?? null) ? $targeting['targeting_value'] : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * Where a campaign is shown, by the codes of the numbers it lists.
     *
     * @param  array<mixed>|null  $geo
     * @param  array<array-key, string>  $codes
     * @return list<string>|null
     */
    private static function countries(?array $geo, array $codes): ?array
    {
        $listed = $geo['country'] ?? null;

        if (! is_array($listed) || $listed === [] || ($geo['countryType'] ?? null) !== true) {
            return null;
        }

        $countries = array_map(fn (mixed $id): ?string => is_int($id) ? $codes[$id] ?? null : null, $listed);

        return in_array(null, $countries, true) ? null : array_values($countries);
    }

    /**
     * @param  array<mixed>|null  $device
     * @return list<string>|null
     */
    private static function devices(?array $device): ?array
    {
        $types = is_array($device['type'] ?? null) ? $device['type'] : [];
        $devices = array_map(fn (mixed $type): ?string => match (is_string($type) ? strtolower($type) : null) {
            'desktop' => 'desktop',
            'mobile', 'tablet' => 'mobile',
            default => null,
        }, $types);

        return $devices === [] || in_array(null, $devices, true) ? null : array_values(array_unique($devices));
    }

    /**
     * The code of each country, by its number.
     *
     * @return array<array-key, string>
     *
     * @throws ConnectorException
     */
    private function countryCodes(ConnectorSession $session): array
    {
        $codes = [];

        foreach (StrictAnswer::rows($this->json($this->get($session, '/misc/countries'))) as $country) {
            $codes[StrictAnswer::id($country['country_id'] ?? null)] = strtoupper(StrictAnswer::id($country['country_iso2'] ?? null));
        }

        return $codes;
    }

    /** How a campaign the account doesn't have is refused isn't written: as one there isn't, or as one closed to it. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return in_array($exception->httpStatus, [403, 404], true);
    }

    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client->withHeaders(self::headers($session))->get(self::BASE.$path));
    }

    /** @return array<string, string> the token, and the answer asked for as the file shows it, not wrapped with the account's balance */
    private static function headers(ConnectorSession $session): array
    {
        return ['X-ACCESS-TOKEN' => (string) $session->get('access_token'), 'X-Response-Balance' => 'off'];
    }

    /** 300 calls a minute, 45 of them for statistics, of which a turn makes five. */
    private function pauseBetweenCalls(): int
    {
        return 250;
    }
}
