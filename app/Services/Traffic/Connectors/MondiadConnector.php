<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Mondiad's API (https://docs.api.members.mondiad.com/): a client ID and
 * secret sign in for a session of a minute or so (SignsInForASession). What
 * it calls a zone is a website, and its SubIDs are the ad zones of one (its
 * help: "anonymized representations of websites and Ad zones"), so a zone ID
 * is a site here and a SubID a zone. Its report takes one breakdown a call: a
 * day is read by campaign, then each campaign that cost something by zone ID.
 *
 * A campaign's list of either is sent whole, and nothing beside it: an update
 * changes only the fields sent. The SubIDs are read as `subIdList` and written
 * as `sourceTargeting`.
 *
 * Every amount is in dollars, the API says. That its days are in GMT, as the
 * panel's are, is taken from the help; how often it may be called isn't said.
 * Unverified until checked on a real key.
 */
final class MondiadConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi {
        failureOf as private failureByStatus;
    }
    use KeepsCampaignBlockLists;
    use SignsInForASession;

    private const string BASE = 'https://gw.api.members.mondiad.com/api/1.0';

    /** Rows of a report asked for at a time; the network may give fewer. */
    private const int PAGE = 500;

    /** Pages a report may take before the answer is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** Campaigns asked about in one call, their IDs in its address. */
    private const int CAMPAIGNS_A_CALL = 50;

    /** What a campaign shows, by its `adType`. */
    private const array FORMATS = [
        'CLASSIC_PUSH' => 'Push', 'IN_PAGE_PUSH' => 'In-page push', 'NATIVE' => 'Native', 'BANNER' => 'Banner', 'INTERSTITIAL' => 'Interstitial',
        'DOMAIN' => 'Domain redirect', 'TELEGRAM' => 'Telegram', 'POP' => 'Popunder', 'VIDEO' => 'Video',
    ];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $account = $this->json($this->get($session, '/account'))['account'] ?? null;

        return new ConnectorAccount(StrictAnswer::id(is_array($account) ? $account['email'] ?? null : null), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        // An ID that is no number names no campaign of the network (campaignBlockList()).
        $campaigns = array_values(array_filter($campaignIds, 'ctype_digit'));

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $costs = [];

        foreach ($this->report($session, $networkDay, ['breakdown' => 'CAMPAIGN', 'sortBy' => 'CAMPAIGN_ID']) as $row) {
            $costs[StrictAnswer::id($row['campaignId'] ?? null)] = StrictAnswer::amount($row['spent'] ?? null);
        }

        return SpendDayReport::campaignByCampaign($campaigns, $costs, fn (string $campaign): array => array_map(function (array $row): array {
            // A row may have no zone to name, and says so; one that doesn't say is no row by zone.
            if (! array_key_exists('zoneId', $row)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            return [
                'site' => $row['zoneId'] === null ? '' : StrictAnswer::id($row['zoneId']),
                'zone' => '',
                'amount' => StrictAnswer::amount($row['spent'] ?? null),
                'clicks' => StrictAnswer::count($row['clicks'] ?? null),
                'impressions' => StrictAnswer::count($row['impressions'] ?? null),
            ];
        }, $this->report($session, $networkDay, ['campaignId' => $campaign, 'breakdown' => 'ZONE_ID', 'sortBy' => 'ZONE_ID'])));
    }

    /** Everything but the devices: they come as numbers, named by a dictionary of its own. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach (array_chunk(array_values(array_filter($campaignIds, 'ctype_digit')), self::CAMPAIGNS_A_CALL) as $ids) {
            try {
                $found = $this->details($session, $ids);
            } catch (ConnectorException $exception) {
                // The network answers with those it has, and so when it has none of them.
                if ($this->unknownCampaign($exception)) {
                    continue;
                }

                throw $exception;
            }

            foreach ($found as $campaign) {
                $types = array_filter((array) ($campaign['adType'] ?? []), 'is_string');
                // A price of a click, of a visit (CPV) or, for a popunder whatever its CPM, of the one impression that is a visit; a CPA or ROAS campaign has a target for a bid.
                $bidModel = match ($campaign['bidType'] ?? null) {
                    'CPC', 'CPV' => 'click',
                    'CPM' => $types === ['POP'] ? 'click' : 'cpm',
                    default => null,
                };
                $bid = $bidModel === null ? null : TrafficMoney::stored(StrictAnswer::amount($campaign['bid'] ?? null), 6);

                $campaigns[] = new NetworkCampaign(
                    id: StrictAnswer::id($campaign['id'] ?? null),
                    name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                    countries: self::countries($campaign),
                    format: $types === [] ? null : implode(', ', array_map(fn (string $type): string => self::FORMATS[$type] ?? $type, $types)),
                    bidModel: $bidModel,
                    bidMobile: $bid,
                    bidDesktop: $bid,
                    // Null is no limit.
                    dailyBudget: TrafficMoney::stored(StrictAnswer::amount($campaign['dailyBudget'] ?? 0), 2),
                );
            }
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

        $campaign = $this->details($session, [$campaignId])[0] ?? [];
        $field = $level === TrafficBlockLevel::Site ? 'zoneIdList' : 'subIdList';
        $mode = $campaign[$field.'Mode'] ?? null;

        if ($mode === 'whitelist') {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        // Null is a campaign without a list; an answer about another campaign, or without the list, is none of its own.
        if (StrictAnswer::id($campaign['id'] ?? null) !== $campaignId || $mode !== 'blacklist' || ! array_key_exists($field, $campaign) || ! is_array($campaign[$field] ?? [])) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        // A zone ID that is no number would go back as zone 0 when the list is sent.
        return new CampaignBlockList(array_values(array_map(
            fn (mixed $ref): string => $level === TrafficBlockLevel::Site ? (string) StrictAnswer::count($ref) : StrictAnswer::id($ref),
            $campaign[$field] ?? [],
        )));
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        $sites = $level === TrafficBlockLevel::Site;
        // What is no zone ID, or no SubID, came with a click made up, and would get the whole list refused.
        $add = array_values(array_filter($add, fn (string $ref): bool => $sites ? ctype_digit($ref) && strlen($ref) <= 10 && (int) $ref <= 2_147_483_647 : preg_match('/\A[^\s\p{C}]{1,255}\z/u', $ref) === 1));

        if ($add === [] && $remove === []) {
            return [null, $list->refs];
        }

        $refs = $this->rewritten($list, $add, $remove);
        $response = $this->authed($session, fn (PendingRequest $client): Response => $client->post(self::BASE.'/advertising/campaign/update', [
            'id' => (int) $campaignId,
            ...($sites ? ['zoneIdListMode' => 'blacklist', 'zoneIdList' => array_map('intval', $refs)] : ['sourceTargetingMode' => 'blacklist', 'sourceTargeting' => $refs]),
        ]));

        // The file doesn't say what the answer to an update holds: the list is read back.
        return [$response->status(), null];
    }

    /**
     * A day's report by one breakdown, every page of it; none where the
     * network says it has no data for the day.
     *
     * @param  array<string, string>  $query
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function report(ConnectorSession $session, string $networkDay, array $query): array
    {
        $rows = [];

        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            try {
                $answer = $this->json($this->get($session, '/report/advertising/campaign?'.http_build_query([...$query, 'startDate' => $networkDay, 'endDate' => $networkDay, 'sortDirection' => 'ASC', 'page' => $page, 'size' => self::PAGE])));
            } catch (ConnectorException $exception) {
                if ($page === 0 && $this->saysNoResults($exception)) {
                    return [];
                }

                throw $exception;
            }

            $found = StrictAnswer::rows($answer['data'] ?? null);
            $rows = [...$rows, ...$found];
            $total = StrictAnswer::count(is_array($answer['meta'] ?? null) ? $answer['meta']['totalRows'] ?? null : null);

            if (count($rows) >= $total) {
                return $rows;
            }

            // Fewer rows than it says there are, and no more to come: a page is missing.
            if ($found === []) {
                break;
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * Campaigns with everything they are set to, those the network has.
     *
     * @param  list<string>  $ids
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function details(ConnectorSession $session, array $ids): array
    {
        return StrictAnswer::rows($this->json($this->get($session, '/advertising/campaign/detail?ids='.implode('&ids=', $ids))));
    }

    /**
     * Where a campaign is shown, unless it is everywhere but in the countries
     * it lists: that, a list of countries can't say.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>|null
     */
    private static function countries(array $campaign): ?array
    {
        $listed = $campaign['countryTargeting'] ?? null;

        return match (true) {
            ! is_array($listed) || ($campaign['countryTargetingMode'] ?? null) !== 'WHITE_LIST' => null,
            in_array('ALL', $listed, true) => [],
            $listed === [] || preg_grep('/\A[A-Z]{2}\z/', $listed) !== $listed => null,
            default => array_values($listed),
        };
    }

    private function openSession(ConnectorSession $session): array
    {
        try {
            $answer = $this->json($this->call(fn (PendingRequest $client): Response => $client->post(self::BASE.'/auth/login', [
                'clientId' => (string) $session->get('client_id'),
                'clientSecret' => (string) $session->get('client_secret'),
            ])));
        } catch (ConnectorException $exception) {
            // An ID or a secret of the wrong form is no good either.
            throw $exception->httpStatus === 400 ? new ConnectorException(TrafficConnectorFailure::Auth, 400) : $exception;
        }

        $opened = is_array($answer['data'] ?? null) ? $answer['data'] : [];

        if (! is_string($opened['token'] ?? null) || $opened['token'] === '') {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return ['token' => $opened['token'], 'seconds' => StrictAnswer::count($opened['durationSeconds'] ?? null)];
    }

    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->authed($session, fn (PendingRequest $client): Response => $client->get(self::BASE.$path));
    }

    /**
     * A day with nothing in it, and campaigns the account doesn't have, are
     * answered with HTTP 404 and words; without the words it is an address
     * that isn't there any more, never a day without spend.
     */
    private function failureOf(Response $response): TrafficConnectorFailure
    {
        return $response->status() === 404 && ! str_starts_with((string) $response->json('message'), 'No results found')
            ? TrafficConnectorFailure::UnexpectedResponse
            : $this->failureByStatus($response);
    }

    private function saysNoResults(ConnectorException $exception): bool
    {
        return $exception->httpStatus === 404 && $exception->failure === TrafficConnectorFailure::Rejected;
    }

    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $this->saysNoResults($exception);
    }

    /** The network writes no limit: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
