<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * The API of AdKernel, the ad server Yeesshh and EZmob run on: every network
 * of it has the same one at its own panel's address, its help at `api/help`
 * there. The key is a user token, made in the panel so that the account's
 * password is given to nobody; it goes in the address.
 *
 * Traffic comes from publishers' feeds, and a feed names its places by
 * SubIDs of its own: a feed is a site here and `feed.subid` a zone, as a
 * campaign's blocklist writes them. One report gives a day by campaign and
 * both (`AdvertiserReports`). What is bought in ad zones — banners, video —
 * is in a report of its own (`CpmAdvertiserReports`), has no feed to block,
 * and isn't read.
 *
 * The two networks' helps are of different ages, and each is asked by the
 * version its own is written for. Yeesshh's (6) gives a campaign a
 * blocklist and an allowlist apart from the older one list with a mode, and
 * says ALLOW and BLOCK; EZmob's (4, printed in July 2025) has the one list
 * alone and says WHITELIST and BLACKLIST. Yeesshh's server answers both
 * versions alike, with every list, and takes a report's time zone in both:
 * which lists a campaign has is read from its answer, not from the version.
 *
 * Neither help shows a report's answer. Its rows under `list`, and their
 * total beside it, were seen on Yeesshh's own server, empty. Not seen yet: a
 * row, taken to say `campaign_id` and `feed_id` as an open-source client of
 * version 6 reads them; EZmob's server; and how often either may be called.
 *
 * Dollars: Yeesshh's agreement counts in them, EZmob takes deposits in them,
 * and the API names no currency. Unverified until checked on real tokens.
 */
final class AdKernelConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    /** Rows of a report asked for at a time. An answer to more than the network gives (100,000 by the older help) would hold the first 200 alone. */
    private const int ROWS = 20_000;

    /** The most campaigns an answer holds. */
    private const int CAMPAIGNS = 200;

    /** Pages an answer may take before it is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** @var array<array-key, array<mixed>>|null the account's campaigns, by ID: a connector is made for one turn, and asks for them once */
    private ?array $campaigns = null;

    /** @param  string  $panel  the address of the network's panel for advertisers, without a slash at its end */
    public function __construct(
        private readonly TrafficConnector $network,
        private readonly string $panel,
        private readonly int $version,
    ) {}

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $account = StrictAnswer::rows($this->ask($session, 'Account')['rows'] ?? null)[0] ?? [];

        return new ConnectorAccount(StrictAnswer::id($account['name'] ?? null), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $campaigns = $this->numbers($campaignIds);

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $zone = ConnectorDescription::of($this->network)->reportsIn;
        $rows = [];

        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            // Every campaign of the account: the report takes one or all of them.
            $report = $this->ask($session, 'AdvertiserReports/campaign,feed,pubsubid', [
                'filters' => "date:{$networkDay}_{$networkDay};time_zone:{$zone}",
                'range' => $page * self::ROWS.'-'.self::ROWS,
            ]);
            $found = StrictAnswer::rows(is_array($report['list'] ?? null) ? $report['list']['rows'] ?? null : null);
            $rows = [...$rows, ...array_map($this->spendRow(...), $found)];

            if (count($found) < self::ROWS) {
                // It says 0 for a day without traffic: a report without its total is none, whatever its rows.
                return SpendDayReport::ofAccount($rows, StrictAnswer::amount(is_array($report['total'] ?? null) ? $report['total']['adv_cost'] ?? null : null), $campaigns);
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /** Its bid isn't the campaign's: each of its offers has one, adjusted by country, feed and SubID. Nor are its countries and devices. */
    public function campaignDetails(): array
    {
        return [TrafficCampaignDetail::Name, TrafficCampaignDetail::DailyBudget];
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        return array_values(array_map(fn (array $campaign): NetworkCampaign => new NetworkCampaign(
            id: StrictAnswer::id($campaign['id'] ?? null),
            name: isset($campaign['name']) ? (string) $campaign['name'] : null,
            // Null is no limit.
            dailyBudget: StrictAnswer::dailyBudget($campaign, 'budget_daily'),
        ), array_intersect_key($this->accountCampaigns($session), array_flip($campaignIds))));
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site, TrafficBlockLevel::Zone];
    }

    /**
     * A line of a list is a feed, a feed's SubID, or a SubID of whatever feed
     * (`.subid`): the last names no one place, is neither shown nor taken off,
     * and goes back as it was.
     */
    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        if (! isset($this->accountCampaigns($session)[$campaignId])) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $rows = $this->json($this->outsideTheReport(fn (): Response => $this->send($session, 'GET', 'Campaign/'.$campaignId)))['response']['rows'] ?? null;
        $campaign = is_array($rows) ? $rows[$campaignId] ?? null : null;

        if (! is_array($campaign) || ! array_key_exists('feedlist_mode', $campaign) || ! is_string($campaign['name'] ?? null)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $listed = match ($campaign['feedlist_mode']) {
            null => [],
            'BLOCK', 'BLACKLIST' => self::lines($campaign, 'feedlist'),
            'ALLOW', 'WHITELIST' => throw new ConnectorException(TrafficConnectorFailure::Unsupported),
            default => throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse),
        };
        $blocked = array_key_exists('feed_block_list', $campaign) ? self::lines($campaign, 'feed_block_list') : null;

        if ($blocked !== null && self::lines($campaign, 'feed_allow_list') !== []) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return new CampaignBlockList(
            array_values(preg_grep($level === TrafficBlockLevel::Site ? '/\A\d+\z/' : '/\A\d+\../', array_unique([...$blocked ?? [], ...$listed])) ?: []),
            // Its name is a field the API asks for in every change.
            ['name' => $campaign['name'], 'mode' => $campaign['feedlist_mode'], 'listed' => $listed, 'blocked' => $blocked],
        );
    }

    /** Written whole, to the blocklist where the campaign has one; from the older list a line is only ever taken off then. */
    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        ['name' => $name, 'mode' => $mode, 'listed' => $listed, 'blocked' => $blocked] = $list->from;
        // One line it takes for no feed or SubID gets the whole list refused: a place made up in a click is not sent, and is not on the list read back.
        $add = array_values(preg_grep($level === TrafficBlockLevel::Site ? '/\A\d+\z/' : '/\A\d+\.[!-~]+\z/', $add) ?: []);
        $change = [];

        if ($blocked === null) {
            $kept = array_values(array_diff([...$listed, ...$add], $remove));
            $change += $kept === $listed ? [] : self::oneList($kept, $mode ?? 'BLACKLIST');
        } else {
            $kept = array_values(array_diff([...$blocked, ...$add], $remove));
            $change += $kept === $blocked ? [] : ['feed_block_list' => implode("\n", $kept)];
            // The two may be one list under two names: what the blocklist held is taken off there alone.
            $older = array_diff($listed, array_diff($remove, $blocked));
            $change += count($older) === count($listed) ? [] : self::oneList($older, $mode);
        }

        if ($change === []) {
            return [null, null];
        }

        return [$this->outsideTheReport(fn (): Response => $this->send($session, 'PUT', 'Campaign/'.$campaignId, body: ['name' => $name, ...$change]))->status(), null];
    }

    /**
     * The one list of feeds with its mode, which may not be empty: without a
     * line left the campaign has neither.
     *
     * @param  array<array-key, string>  $lines
     * @return array{feedlist_mode: string|null, feedlist: string|null}
     */
    private static function oneList(array $lines, ?string $mode): array
    {
        return $lines === [] ? ['feedlist_mode' => null, 'feedlist' => null] : ['feedlist_mode' => $mode, 'feedlist' => implode("\n", $lines)];
    }

    /**
     * The lines of a list, null being none of them.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private static function lines(array $campaign, string $list): array
    {
        $text = array_key_exists($list, $campaign) ? $campaign[$list] ?? '' : null;

        if (! is_string($text)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return array_values(array_filter(array_map(trim(...), preg_split('/\R/', $text) ?: []), fn (string $line): bool => $line !== ''));
    }

    /**
     * @param  array<mixed>  $row
     * @return array{campaign: string, site: string, zone: string, amount: string, clicks: int, impressions: int}
     *
     * @throws ConnectorException
     */
    private function spendRow(array $row): array
    {
        $feed = StrictAnswer::id($row['feed_id'] ?? null);
        $subId = array_key_exists('pubsubid', $row) ? $row['pubsubid'] ?? '' : null;

        if (! is_string($subId) && ! is_int($subId)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $subId = trim((string) $subId);

        return [
            'campaign' => StrictAnswer::id($row['campaign_id'] ?? null),
            'site' => $feed,
            // Traffic a feed gave no SubID of is the feed's own.
            'zone' => in_array($subId, ['', '<blank>'], true) ? '' : $feed.'.'.$subId,
            'amount' => StrictAnswer::amount($row['adv_cost'] ?? null),
            'clicks' => StrictAnswer::count($row['adv_clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['adv_impressions'] ?? null),
        ];
    }

    /**
     * @return array<array-key, array<mixed>>
     *
     * @throws ConnectorException
     */
    private function accountCampaigns(ConnectorSession $session): array
    {
        if ($this->campaigns !== null) {
            return $this->campaigns;
        }

        $campaigns = [];

        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $answer = $this->ask($session, 'Campaign', ['columns' => 'id,name,budget_daily', 'range' => $page * self::CAMPAIGNS.'-'.self::CAMPAIGNS]);
            $found = StrictAnswer::rows($answer['rows'] ?? null);

            foreach ($found as $campaign) {
                $campaigns[StrictAnswer::id($campaign['id'] ?? null)] = $campaign;
            }

            if (count($campaigns) >= StrictAnswer::count($answer['total'] ?? null)) {
                return $this->campaigns = $campaigns;
            }

            // Fewer than it says there are, and no more to come.
            if ($found === []) {
                break;
            }
        }

        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * What a read answers with.
     *
     * @param  array<string, string>  $query
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function ask(ConnectorSession $session, string $resource, array $query = []): array
    {
        $response = $this->send($session, 'GET', $resource, $query)->json('response');

        return is_array($response) ? $response : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * A call that went through: a refusal says so in `status`, whatever it is
     * sent with.
     *
     * @param  array<string, string>  $query
     * @param  array<string, string|null>|null  $body
     *
     * @throws ConnectorException
     */
    private function send(ConnectorSession $session, string $method, string $resource, array $query = [], ?array $body = null): Response
    {
        $response = $this->call(fn (PendingRequest $client): Response => $client
            ->withQueryParameters([...$query, 'version' => $this->version, 'userToken' => (string) $session->get('user_token')])
            ->send($method, $this->panel.'/api/'.$resource, $body === null ? [] : ['json' => $body]));

        return match ($this->json($response)['status'] ?? null) {
            'OK' => $response,
            'Error' => throw new ConnectorException($this->failureOf($response), $response->status()),
            default => throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse, $response->status()),
        };
    }

    /** How it words a token it doesn't know isn't documented: whatever it says of one, or of signing in, is about the key. */
    private function failureOf(Response $response): TrafficConnectorFailure
    {
        $said = $response->json('message');

        return match (true) {
            in_array($response->status(), [401, 403], true), is_string($said) && preg_match('/token|authori[sz]|authenticat|log ?in/i', $said) === 1 => TrafficConnectorFailure::Auth,
            $response->status() === 429 => TrafficConnectorFailure::RateLimited,
            $response->serverError() => TrafficConnectorFailure::Unavailable,
            default => TrafficConnectorFailure::Rejected,
        };
    }

    /** No limit is documented: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
