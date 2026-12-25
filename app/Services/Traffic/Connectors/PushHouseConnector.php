<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Push.House's API, the second version (https://api.push.house/openapi.json).
 * The token goes as it is in the `Authorization` header.
 *
 * Statistics take one grouping a call: a day is read by date for all the
 * campaigns together, then campaign by campaign by site — a "subaccount"
 * there, which its links call {site} — and is whole once the sites add up to
 * it. The days are of UTC, because they are asked for so.
 *
 * A campaign blocks sites by the "audience" it points to, a list of its own
 * that several campaigns may share, sent back whole as it was read but for the
 * sites changed. A campaign without one is left alone: attaching it one would
 * change the campaign itself, which may stop it for moderation.
 *
 * Not documented, and guessed: that a row by site names it `subacc`, as the
 * grouping and the sorting do — the file shows a row by date alone; and how
 * often the API may be called. What a price and a daily limit are of isn't
 * said either, so neither is read. Dollars: the network keeps every balance in
 * them, and the API names no currency. Unverified until checked on the owner's
 * token.
 */
final class PushHouseConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://api.push.house/v2';

    /** Rows of statistics asked for at a time. */
    private const int PAGE = 500;

    /** Campaigns asked for at a time. */
    private const int CAMPAIGNS = 100;

    /** Pages a list may take before it is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $user = $this->data($this->get($session, '/me'));
        StrictAnswer::id($user['id'] ?? null);

        return new ConnectorAccount((string) ($user['name'] ?? $user['email'] ?? 'Push.House account'), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $campaigns = $this->numbers($campaignIds);

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $short = TrafficMoney::of(0);

        foreach ($this->statistics($session, $networkDay, 'date', $campaigns) as $row) {
            if (substr(StrictAnswer::id($row['date'] ?? null), 0, 10) !== $networkDay) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $short = $short->plus(TrafficMoney::of(StrictAnswer::amount($row['spend'] ?? null)));
        }

        $rows = [];

        foreach ($short->isZero() ? [] : $campaigns as $campaign) {
            foreach ($this->statistics($session, $networkDay, 'subacc', [$campaign]) as $row) {
                $rows[] = $read = [
                    'campaign' => $campaign,
                    'site' => StrictAnswer::id($row['subacc'] ?? null),
                    'zone' => '',
                    'amount' => StrictAnswer::amount($row['spend'] ?? null),
                    'clicks' => StrictAnswer::count($row['clicksUniq'] ?? null),
                    'impressions' => StrictAnswer::count($row['shows'] ?? null),
                ];
                $short = $short->minus(TrafficMoney::of($read['amount']));
            }
        }

        // Less than a cent is the network's rounding of its rows; a whole one is a site missing.
        return new SpendDayReport($rows, $short->abs()->isLessThan('0.01'));
    }

    public function campaignDetails(): array
    {
        return [TrafficCampaignDetail::Name, TrafficCampaignDetail::Format, TrafficCampaignDetail::Countries];
    }

    /** Found in the list of the account's own, read until each is: one made up in a click is not there, and is left out. */
    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $wanted = array_flip($this->numbers($campaignIds));
        $campaigns = [];
        $read = 0;

        for ($page = 0; $wanted !== [] && $page < self::MOST_PAGES; $page++) {
            $rows = StrictAnswer::rows($this->data($this->get($session, '/campaigns', ['limit' => self::CAMPAIGNS, 'offset' => $read, 'sort' => 'id', 'order' => 'desc'])));

            foreach ($rows as $campaign) {
                $id = StrictAnswer::id($campaign['id'] ?? null);

                if (! isset($wanted[$id])) {
                    continue;
                }

                unset($wanted[$id]);
                $country = strtoupper((string) ($campaign['country'] ?? ''));
                $campaigns[] = new NetworkCampaign(
                    id: $id,
                    name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                    // One campaign is for one country.
                    countries: preg_match('/\A[A-Z]{2}\z/', $country) === 1 ? [$country] : null,
                    format: isset($campaign['trafficType']) ? (string) $campaign['trafficType'] : null,
                );
            }

            if ($rows === []) {
                break;
            }

            $read += count($rows);
        }

        return $campaigns;
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site];
    }

    /** The sites of the audience the campaign points to; none for a campaign without one, which blocks nothing. */
    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        if ($this->numbers([$campaignId]) === []) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $campaign = $this->data($this->outsideTheReport(fn (): Response => $this->get($session, '/campaign/'.$campaignId)));

        if (! array_key_exists('audienceId', $campaign)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        if (in_array($campaign['audienceId'], [null, 0, '0'], true)) {
            return new CampaignBlockList([]);
        }

        $id = (string) StrictAnswer::count($campaign['audienceId']);
        $audience = $this->data($this->outsideTheReport(fn (): Response => $this->get($session, '/audience/'.$id)));
        $sites = $audience['subaccs']['values'] ?? null;
        $color = $audience['subaccs']['color'] ?? null;

        if ($color === 'white') {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        if ($color !== 'black' || ! is_array($sites)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        // A site is a number: one that isn't would go back as site 0 when the list is rewritten.
        return new CampaignBlockList(array_values(array_map(fn (mixed $site): string => (string) StrictAnswer::count($site), $sites)), ['id' => $id, 'audience' => $audience]);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        $add = $this->numbers($add);

        if ($add === [] && $remove === []) {
            return [null, $list->refs];
        }

        if ($list->from === null) {
            throw new ConnectorException(TrafficConnectorFailure::NoList);
        }

        ['id' => $id, 'audience' => $audience] = $list->from;
        // What an audience holds beside the sites goes back as it was read, but for what it holds none of.
        $kept = array_filter(array_intersect_key($audience, ['name' => true, 'ips' => true, 'retargeting' => true]), fn (mixed $value): bool => $value !== null);
        $sites = ['color' => 'black', 'values' => array_map('intval', $this->rewritten($list, $add, $remove))];

        return [$this->outsideTheReport(fn (): Response => $this->call(fn (PendingRequest $client): Response => $this->signed($client, $session)->patch(self::BASE.'/audience/'.$id, [...$kept, 'subaccs' => $sites])))->status(), null];
    }

    /**
     * A day's statistics, every page of them, by one grouping.
     *
     * @param  'date'|'subacc'  $by
     * @param  list<string>  $campaigns
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function statistics(ConnectorSession $session, string $day, string $by, array $campaigns): array
    {
        $rows = [];

        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $read = StrictAnswer::rows($this->data($this->get($session, '/statistics', [
                'startDate' => $day, 'endDate' => $day, 'timeZone' => 'Etc/GMT', 'format' => 'All', 'source' => 'All',
                'groupBy' => $by, 'sort' => $by, 'limit' => self::PAGE, 'offset' => count($rows),
            ], $campaigns)));
            $rows = [...$rows, ...$read];

            if (count($read) < self::PAGE) {
                return $rows;
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * @param  array<string, int|string>  $query
     * @param  list<string>  $campaigns  only these, where any is named
     */
    private function get(ConnectorSession $session, string $path, array $query = [], array $campaigns = []): Response
    {
        $address = self::BASE.$path.($query === [] ? '' : '?'.implode('&', [http_build_query($query), ...array_map(fn (string $id): string => 'campaigns[]='.$id, $campaigns)]));

        return $this->call(fn (PendingRequest $client): Response => $this->signed($client, $session)->get($address));
    }

    private function signed(PendingRequest $client, ConnectorSession $session): PendingRequest
    {
        return $client->withHeaders(['Authorization' => (string) $session->get('api_token')]);
    }

    /**
     * What an answer holds, which every one has under `data`.
     *
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function data(Response $response): array
    {
        $data = $this->json($response)['data'] ?? null;

        return is_array($data) ? $data : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /** A wrong token is refused with 401: 403 for a campaign is one of somebody else's, made up in a click. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return in_array($exception->httpStatus, [403, 404], true);
    }

    /** The network writes no limit: a call a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 1_000;
    }
}
