<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * The API of EXADS, the software ExoClick and TrafficFactory both run on:
 * one API file (https://api.exoclick.com/v2/docs/swagger.json, the same
 * byte for byte at api.trafficfactory.com), two addresses. An API token signs
 * in for a session (SignsInForASession). Spend from `statistics/a/global` by
 * day, campaign and zone — and by site where the network counts by domain —
 * what a row is grouped by under its `group_by`, checked against the
 * report's own total. A campaign is read by its ID, one call each: only that
 * answer says its countries. Its price and budget are left unread — the file
 * doesn't say whether they are dollars or cents, and its examples say both.
 *
 * Zones are blocked by rewriting the campaign's zones whole, each as an
 * object, its price and sub IDs sent back as they were; sites, by their
 * domain, by adding to and taking off the campaign's blocked sites. Both are
 * read from the campaign alone, nothing written, so the sync sees what was
 * blocked in the network's own panel.
 *
 * A dollar account only. Unverified until checked on the owner's token.
 */
final class ExadsConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;
    use SignsInForASession;

    /** Rows of statistics asked for at a time; a network may answer with fewer. */
    private const int PAGE = 500;

    /** Pages a day may take before the answer is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** What a campaign may block (GET /network/settings: campaign_max_zones, campaign_max_blocked_domains). */
    private const int MOST_ZONES = 4000;

    private const int MOST_SITES = 2000;

    /** How a campaign takes its zones (`zone_targeting.type`): all but those listed, only those, or every one. */
    private const int ZONES_EXCLUDED = 0;

    private const int ZONES_INCLUDED = 1;

    private const int ZONES_ALL = 2;

    /**
     * @param  string  $base  the network's API, without a slash at its end
     * @param  bool  $bySite  whether the network counts and blocks by a site's domain
     */
    public function __construct(
        private readonly TrafficConnector $network,
        private readonly string $base,
        private readonly bool $bySite,
    ) {}

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $answer = $this->json($this->authed($session, fn (PendingRequest $client): Response => $client->get($this->base.'/user')));
        // The key's own user, in a list; `result` is where clients of the API find what its file shows at the top (details()).
        $user = $answer['users'][0] ?? $answer['result'][0] ?? $answer['result'] ?? null;
        $user = is_array($user) ? $user : [];
        $currency = strtoupper(trim((string) ($user['currency'] ?? '')));

        // An answer that doesn't say the account's currency proves nothing about it: its spend is never taken for dollars.
        if ($currency === '') {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        if ($currency !== 'USD') {
            throw new ConnectorException(TrafficConnectorFailure::Currency);
        }

        return new ConnectorAccount((string) ($user['username'] ?? $user['email'] ?? $this->network->label().' account'), $currency);
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        // An ID that is no number names no campaign of the network (details()).
        $campaigns = array_values(array_filter($campaignIds, 'ctype_digit'));

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $rows = [];
        $total = null;

        for ($page = 0; ; $page++) {
            if ($page === self::MOST_PAGES) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $answer = $this->statistics($session, $networkDay, $campaigns, count($rows));
            $result = StrictAnswer::rows($answer['result'] ?? null);
            $total ??= isset($answer['result_total']['cost']) ? (float) StrictAnswer::amount($answer['result_total']['cost']) : null;
            $rows = [...$rows, ...array_map(fn (array $row): array => $this->spendRow($row, $networkDay), $result)];
            // The network says how many rows a page took, which may be fewer than asked for.
            $taken = $answer['request_metadata']['limit'] ?? null;

            if (count($result) < min(self::PAGE, is_numeric($taken) && (int) $taken > 0 ? (int) $taken : self::PAGE)) {
                break;
            }
        }

        $sum = array_sum(array_map(fn (array $row): float => (float) $row['amount'], $rows));
        $closed = CarbonImmutable::parse($networkDay, ConnectorDescription::of($this->network)->reportsIn)->addDay()->isPast();
        $tolerance = $closed ? 0.01 : max(0.01, ($total ?? 0) * 0.01);

        return new SpendDayReport($rows, $total !== null && abs($total - $sum) <= $tolerance);
    }

    public function campaignDetails(): array
    {
        return [TrafficCampaignDetail::Name, TrafficCampaignDetail::Format, TrafficCampaignDetail::Countries];
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach ($campaignIds as $id) {
            // A campaign the network doesn't know — deleted there, a typo, a forged click — is left out.
            try {
                $details = $this->details($session, $id);
            } catch (ConnectorException $exception) {
                if ($this->unknownCampaign($exception)) {
                    continue;
                }

                throw $exception;
            }

            $campaign = is_array($details['campaign'] ?? null) ? $details['campaign'] : [];
            // A campaign that targets no country is shown in every one; an entry without its code leaves the list unread, never shorter than it is.
            $targeted = $details['countries']['targeted'] ?? null;
            $countries = is_array($targeted) ? array_values(array_map(fn (mixed $country): string => strtoupper((string) ($country['iso2'] ?? '')), $targeted)) : null;

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: $countries === null || in_array('', $countries, true) ? null : $countries,
                format: isset($campaign['advertiser_ad_type_label']) ? (string) $campaign['advertiser_ad_type_label'] : null,
            );
        }

        return $campaigns;
    }

    public function blockLevels(): array
    {
        return $this->bySite ? [TrafficBlockLevel::Site, TrafficBlockLevel::Zone] : [TrafficBlockLevel::Zone];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        $details = $this->details($session, $campaignId);

        if ($level === TrafficBlockLevel::Site) {
            $urls = array_map(fn (array $site): string => StrictAnswer::id($site['url'] ?? null), StrictAnswer::rows($details['sites']['blocked'] ?? null));
            // As a visit's site comes: the domain alone, whatever way it was typed in the panel.
            $domains = array_map(fn (string $url): string => (string) preg_replace('#^https?://|/.*$#i', '', $url), $urls);

            return new CampaignBlockList($domains, array_combine($domains, $urls));
        }

        $type = StrictAnswer::count($details['zone_targeting']['type'] ?? null);

        if ($type === self::ZONES_INCLUDED) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        if ($type !== self::ZONES_EXCLUDED && $type !== self::ZONES_ALL) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $zones = StrictAnswer::rows($details['zones'] ?? null);
        // A zone is a number: one that isn't would go back as zone 0 when the list is rewritten.
        $refs = array_map(fn (array $zone): string => (string) StrictAnswer::count($zone['idzone'] ?? null), $zones);

        // A campaign that takes every zone blocks none, whatever zones it still keeps.
        return new CampaignBlockList($type === self::ZONES_ALL ? [] : $refs, [
            'zones' => array_combine($refs, $zones),
            'targeting' => array_intersect_key($details['zone_targeting'], ['type' => true, 'network_selection' => true, 'partner_networks' => true]),
        ]);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // A site is blocked by its domain and a zone by its number: one that came with a click as anything else — a site's ID, from a link that
        // passes `{site_id}` — is not sent, and is not on the list read.
        $add = array_values(array_filter($add, fn (string $ref): bool => $level === TrafficBlockLevel::Site ? preg_match('/\A[^\s\/:@]+\.[^\s\/:@]+\z/u', $ref) === 1 : ctype_digit($ref)));

        return match (true) {
            $add === [] && $remove === [] => [null, $list->refs],
            $level === TrafficBlockLevel::Site => [$this->changeSites($session, $campaignId, $list, $add, $remove), null],
            default => [$this->rewriteZones($session, $campaignId, $list, $add, $remove), null],
        };
    }

    /**
     * Takes the domains off and adds the others, each in one call.
     *
     * @param  list<string>  $add
     * @param  list<string>  $remove
     */
    private function changeSites(ConnectorSession $session, string $campaignId, CampaignBlockList $list, array $add, array $remove): ?int
    {
        $address = $this->base.'/campaigns/'.$campaignId.'/blocked/sites';
        // Counted before a call is made: a list too long is refused whole.
        $this->rewritten($list, $add, $remove, self::MOST_SITES);
        $written = array_map(fn (string $site): string => $list->from[$site], $remove);

        return $this->eachInTurn(array_filter([
            $remove === [] ? null : fn (): Response => $this->authed($session, fn (PendingRequest $client): Response => $client->delete($address, $written)),
            $add === [] ? null : fn (): Response => $this->authed($session, fn (PendingRequest $client): Response => $client->post($address, $add)),
        ]));
    }

    /**
     * Sends the campaign's zones whole: those it blocks as they were read,
     * those added, and its choice of network and partners as it was, which the
     * API takes only together. With none left it takes every zone, as the
     * panel puts a campaign whose last zone is let go.
     *
     * @param  list<string>  $add
     * @param  list<string>  $remove
     */
    private function rewriteZones(ConnectorSession $session, string $campaignId, CampaignBlockList $list, array $add, array $remove): int
    {
        $refs = $this->rewritten($list, $add, $remove, self::MOST_ZONES);
        ['zones' => $were, 'targeting' => $targeting] = $list->from;

        // Zones kept by a campaign that takes every zone may hold prices of their own: written with the change they would be blocked, without it, lost.
        if ($list->refs === [] && $were !== []) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return $this->authed($session, fn (PendingRequest $client): Response => $client->put($this->base.'/campaigns/'.$campaignId, [
            'zones' => array_map(fn (string $ref): array => [
                'id' => (int) $ref,
                ...array_filter(array_intersect_key($were[$ref] ?? [], ['price' => true, 'sub_id_target_type' => true, 'sub_ids' => true]), fn (mixed $value): bool => $value !== null),
            ], $refs),
            'zone_targeting' => [...$targeting, 'type' => $refs === [] ? self::ZONES_ALL : self::ZONES_EXCLUDED],
        ]))->status();
    }

    /**
     * A page of the day's report. At most two fields order it, and a zone is
     * one site's, so campaign and zone put its rows in an order that holds
     * from page to page.
     *
     * @param  list<string>  $campaignIds
     * @return array<mixed>
     */
    private function statistics(ConnectorSession $session, string $networkDay, array $campaignIds, int $offset): array
    {
        // 25 calls for statistics a minute, beside the limit on every call.
        $this->pace(2_400, 'statistics');

        return $this->json($this->authed($session, fn (PendingRequest $client): Response => $client->post($this->base.'/statistics/a/global', [
            'group_by' => ['date', 'campaign_id', 'zone_id', ...($this->bySite ? ['site_hostname'] : [])],
            'filter' => ['date_from' => $networkDay, 'date_to' => $networkDay, 'campaign_id' => array_map('intval', $campaignIds), 'exclude_deleted' => 0],
            'projection' => ['base'],
            'totals' => 1,
            'limit' => self::PAGE,
            'offset' => $offset,
            'order_by' => [['field' => 'campaign_id', 'order' => 'asc'], ['field' => 'zone_id', 'order' => 'asc']],
        ])));
    }

    /**
     * A row of the report: its figures at the top, what it is grouped by under
     * `group_by`, each grouping an object of its own — the file shows every
     * one but the site's domain, read as the others that are a value and no
     * ID (`date.date`, `sub.sub`). A row that doesn't say its day, campaign,
     * zone or site — a site with no name says so with an empty one — fails
     * the read.
     *
     * @param  array<mixed>  $row
     * @return array{campaign: string, site: string, zone: string, amount: string, clicks: int, impressions: int}
     */
    private function spendRow(array $row, string $networkDay): array
    {
        $by = is_array($row['group_by'] ?? null) ? $row['group_by'] : [];
        $saysSite = is_string($by['site_hostname']['site_hostname'] ?? null);

        if (substr(StrictAnswer::id($by['date']['date'] ?? null), 0, 10) !== $networkDay || ($this->bySite && ! $saysSite)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return [
            'campaign' => StrictAnswer::id($by['campaign_id']['id'] ?? null),
            'site' => $this->bySite ? trim($by['site_hostname']['site_hostname']) : '',
            'zone' => StrictAnswer::id($by['zone_id']['id'] ?? null),
            'amount' => StrictAnswer::amount($row['cost'] ?? null),
            'clicks' => StrictAnswer::count($row['clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['impressions'] ?? null),
        ];
    }

    /**
     * One campaign with its targeting. The API file shows it at the top of
     * the answer; clients of the API find it under `result`, as other answers
     * are.
     *
     * @return array<mixed>
     */
    private function details(ConnectorSession $session, string $campaignId): array
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $answer = $this->json($this->authed($session, fn (PendingRequest $client): Response => $client->get($this->base.'/campaigns/'.$campaignId.'?detailed=true')));

        return is_array($answer['result'] ?? null) ? $answer['result'] : $answer;
    }

    private function openSession(ConnectorSession $session): array
    {
        $login = $this->json($this->call(fn (PendingRequest $client): Response => $client->post($this->base.'/login', ['api_token' => (string) $session->get('api_token')])));
        $type = strtolower((string) ($login['type'] ?? ''));

        if ($type === '2fa') {
            throw new ConnectorException(TrafficConnectorFailure::TwoFactor);
        }

        if ($type !== 'bearer' || ! is_string($login['token'] ?? null) || $login['token'] === '') {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return ['token' => $login['token'], 'seconds' => min((int) ($login['expires_in'] ?? 3600), 3600)];
    }

    /** 150 calls a minute. */
    private function pauseBetweenCalls(): int
    {
        return 400;
    }
}
