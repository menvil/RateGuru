<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;

/**
 * HilltopAds' API for advertisers, as its help centre describes the calls
 * (https://hilltopads.com/advertisers-help/en/collections/8968731-api). The
 * key goes in the address, as `key`, and a refusal may come with HTTP 200:
 * `{"status":"error","errors":[…],"result":[]}`.
 *
 * The help says nothing of what is answered. Statistics are read under the
 * names clients of the API use on real accounts: `result` holds each group's
 * rows by what it is grouped by — a day, a campaign, a zone — with `revenue`,
 * `impressions` and `clicks`, and a campaign's title as `campaignTitle`. A row
 * by zone doesn't say its campaign, nor one by campaign its day, so a day is
 * read by date first, which has to answer for the day asked for, then by
 * campaign, then each campaign by zone, each held to the one before.
 *
 * The black list of a campaign is taken to be a list of IDs, which no client
 * shows either; another answer fails the read, and nothing is written from
 * it. The network takes up to an hour to change it: what it answers to a
 * change stands, and no list is read back.
 *
 * Days are of UTC, as the panel's statistics are updated by. Unverified until
 * checked on the owner's key.
 */
final class HilltopAdsConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://api.hilltopads.com/advertiser';

    /** How far back a campaign is looked for by its traffic, to be named: the days a source reads back when it is connected. */
    private const int DAYS_OF_CAMPAIGNS = 30;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $account = $this->result($session, '/balance');
        StrictAnswer::amount($account['balance'] ?? null);

        // An answer that doesn't say the account's currency proves nothing about it: its spend is never taken for dollars.
        if (StrictAnswer::id($account['currency'] ?? null) !== 'USD') {
            throw new ConnectorException(TrafficConnectorFailure::Currency);
        }

        return new ConnectorAccount('HilltopAds account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $campaigns = $this->ids($campaignIds);
        $days = $campaigns === [] ? [] : $this->statistics($session, $networkDay, $networkDay, 'date');

        if ($days === []) {
            return new SpendDayReport([], true);
        }

        if (array_keys($days) !== [$networkDay]) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $costs = array_map($this->spent(...), $this->statistics($session, $networkDay, $networkDay, 'campaignId'));
        $short = array_reduce($costs, fn (BigDecimal $left, BigDecimal $cost): BigDecimal => $left->minus($cost), $this->spent($days[$networkDay]));
        $report = SpendDayReport::campaignByCampaign($campaigns, array_map('strval', $costs), fn (string $campaign): array => $this->zones($session, $networkDay, $campaign));

        // Less than a cent is the network's rounding of its rows; a whole one is a campaign missing.
        return new SpendDayReport($report->rows, $report->complete && $short->abs()->isLessThan('0.01'));
    }

    /** Its name alone, which stands beside its statistics: the help doesn't show what a campaign's own read answers with. */
    public function campaignDetails(): array
    {
        return [TrafficCampaignDetail::Name];
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $wanted = $this->ids($campaignIds);

        if ($wanted === []) {
            return [];
        }

        $today = CarbonImmutable::now('UTC');
        $campaigns = [];

        foreach ($this->statistics($session, $today->subDays(self::DAYS_OF_CAMPAIGNS)->toDateString(), $today->toDateString(), 'campaignId') as $id => $rows) {
            if (in_array((string) $id, $wanted, true)) {
                $campaigns[] = new NetworkCampaign(id: (string) $id, name: isset($rows[0]['campaignTitle']) ? (string) $rows[0]['campaignTitle'] : null);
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
        if ($this->ids([$campaignId]) === []) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $zones = $this->result($session, '/campaignBlackList', $this->ofCampaign($campaignId));

        if (! array_is_list($zones)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $zones = array_map(StrictAnswer::id(...), $zones);

        // Up to an hour behind what it was told: of a zone not on it, it says nothing — taken off all the same, and never taken for let back in.
        return new CampaignBlockList($zones, named: $zones);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        $status = null;
        $added = $this->taken($session, 'POST', '/addToBlackList', $campaignId, $this->ids($add), $status);
        $removed = $this->taken($session, 'DELETE', '/removeFromBlackList', $campaignId, $this->ids($remove), $status);

        return [$status, array_values(array_diff([...$list->refs, ...$added], $removed))];
    }

    /**
     * Those of the zones the network took a change of. One it doesn't know may
     * have it refuse them all, so refused together they are sent by halves, until it is alone.
     *
     * @param  list<string>  $zones
     * @param  int|null  $status  of the last answer
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function taken(ConnectorSession $session, string $method, string $path, string $campaignId, array $zones, ?int &$status): array
    {
        if ($zones === []) {
            return [];
        }

        try {
            $sent = implode(',', $zones);
            $this->answer($session, $method, $path, [...$this->ofCampaign($campaignId), 'sourceID' => $sent, 'sourceId' => $sent]);
            $status = 200;

            return $zones;
        } catch (ConnectorException $exception) {
            if ($exception->failure !== TrafficConnectorFailure::Rejected) {
                throw $exception;
            }

            $status = $exception->httpStatus;

            if (count($zones) === 1) {
                return [];
            }

            $taken = [];

            foreach (array_chunk($zones, intdiv(count($zones) + 1, 2)) as $half) {
                $taken = [...$taken, ...$this->taken($session, $method, $path, $campaignId, $half, $status)];
            }

            return $taken;
        }
    }

    /**
     * A campaign's day by zone.
     *
     * @return list<array{site: string, zone: string, amount: string, clicks: int, impressions: int}>
     *
     * @throws ConnectorException
     */
    private function zones(ConnectorSession $session, string $networkDay, string $campaignId): array
    {
        $zones = $this->statistics($session, $networkDay, $networkDay, 'zoneId', $this->ofCampaign($campaignId));

        return array_map(fn (string $zone, array $rows): array => [
            'site' => '',
            'zone' => $zone,
            'amount' => TrafficMoney::stored($this->spent($rows)),
            'clicks' => array_sum(array_map(fn (array $row): int => StrictAnswer::count($row['clicks'] ?? null), $rows)),
            'impressions' => array_sum(array_map(fn (array $row): int => StrictAnswer::count($row['impressions'] ?? null), $rows)),
        ], array_map('strval', array_keys($zones)), $zones);
    }

    /** @param  list<array<mixed>>  $rows */
    private function spent(array $rows): BigDecimal
    {
        return array_reduce($rows, fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus(TrafficMoney::of(StrictAnswer::amount($row['revenue'] ?? null))), TrafficMoney::of(0));
    }

    /**
     * The rows of each group, by what it is grouped by; none for a period
     * with nothing in it. Groups that don't say what of, or say a day where
     * none was asked for, are of another report than the one asked for.
     *
     * The help spells a parameter one way in its table and another in its
     * example, and a client found that the API ignores one of them, answering
     * for yesterday: both are sent.
     *
     * @param  'date'|'campaignId'|'zoneId'  $group
     * @param  array<string, string>  $of
     * @return array<array-key, list<array<mixed>>>
     *
     * @throws ConnectorException
     */
    private function statistics(ConnectorSession $session, string $from, string $to, string $group, array $of = []): array
    {
        $groups = $this->result($session, '/listStats', ['Date' => $from, 'date' => $from, 'Date2' => $to, 'date2' => $to, 'group' => $group, ...$of]);
        $days = preg_grep('/\A\d{4}-\d{2}-\d{2}/', array_map('strval', array_keys($groups)));

        if ($groups !== [] && (array_is_list($groups) || ($group === 'date') === ($days === []))) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return array_map(StrictAnswer::rows(...), $groups);
    }

    /** @return array<string, string> */
    private function ofCampaign(string $campaignId): array
    {
        return ['campaignID' => $campaignId, 'campaignId' => $campaignId];
    }

    /**
     * What a read answers with.
     *
     * @param  array<string, string>  $query
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function result(ConnectorSession $session, string $path, array $query = []): array
    {
        $result = $this->answer($session, 'GET', $path, $query)['result'] ?? null;

        return is_array($result) ? $result : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * @param  array<string, string>  $query
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function answer(ConnectorSession $session, string $method, string $path, array $query): array
    {
        $response = $this->call(fn (PendingRequest $client) => $client->withQueryParameters(['key' => (string) $session->get('api_key'), ...$query])->send($method, self::BASE.$path));
        $answer = $this->json($response);

        if (($answer['status'] ?? null) === 'error') {
            $said = implode(' ', array_filter((array) ($answer['errors'] ?? []), 'is_string'));

            throw new ConnectorException(preg_match('/api key|unauthori[sz]ed/i', $said) === 1 ? TrafficConnectorFailure::Auth : TrafficConnectorFailure::Rejected, $response->status());
        }

        return ($answer['status'] ?? null) === 'success' ? $answer : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /** The network gives no code to a campaign it doesn't know: to refuse its list is to say so. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected;
    }

    /**
     * Those that can be IDs of the network's, letters and digits: any other
     * came with a click made up.
     *
     * @param  array<array-key, string>  $refs
     * @return list<string>
     */
    private function ids(array $refs): array
    {
        return array_values((array) preg_grep('/\A[A-Za-z0-9]{1,40}\z/', $refs));
    }

    /** The network writes no limit: a call a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 1_000;
    }
}
