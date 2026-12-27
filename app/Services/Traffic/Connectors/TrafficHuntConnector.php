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
use stdClass;

/**
 * TrafficHunt's API for advertisers
 * (https://adv.traffichunt.com/apiv3/v3/swagger-ui.html), which answers only
 * the addresses its manager was told of. It has no key: the account's login
 * and the MD5 of its password sign in for a session (SignsInForASession),
 * sent as the header `sessionid`. The MD5 opens the account as the password
 * does, and is all that is kept of it (openSession()).
 *
 * The file names a report's fields and doesn't say what they are of. The
 * panel, whose script calls the same addresses, does: the `revenue` is the
 * network's, so the advertiser's spend, shown as "Spend ($)", where `cost` and
 * `paidCost` are what a publisher is given. A day is one report by campaign
 * and ad space, asked for as the panel asks it. An ad space is a site here:
 * `aid` in the report, `[source_id]` in the link, `id` in what a campaign
 * excludes.
 *
 * A campaign on "All Zones" (`RON`) buys every ad space but those it excludes.
 * One on "Target Zones" (`PerSite`) buys those it lists, and the API adds an
 * ad space taken off the blacklist to the campaign by itself: letting one go
 * could buy a place the campaign never had, so it is left alone.
 *
 * Not documented: the time zone of a day, taken for UTC, in which the panel
 * has a campaign's hours; how long a session lives, and how often the API may
 * be called. Unverified until checked on the owner's account.
 */
final class TrafficHuntConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;
    use SignsInForASession;

    private const string BASE = 'https://adv.traffichunt.com/apiv3/v3';

    /** Its IDs are 32-bit numbers: a larger one, out of a click made up, would have the whole call refused. */
    private const int LARGEST_ID = 2_147_483_647;

    /** Ad spaces sent in a call: how many it takes isn't documented. */
    private const int AD_SPACES_A_CALL = 100;

    /** How long a session is used, in seconds; one that ends sooner is refused with a 401, and another opened. */
    private const int SESSION_SECONDS = 1800;

    private const array FORMATS = [
        'REGULAR' => 'Banner', 'POPUNDER' => 'Popunder', 'MA_POPUNDER' => 'Members area popunder', 'NATIVE' => 'Native',
        'IN_PAGE_NATIVE' => 'In-page native', 'BRAND' => 'Brand', 'VIDEO' => 'Video',
    ];

    /** What a campaign pays for, by its `paytype`: a thousand impressions, or a click. */
    private const array BID_MODELS = [1 => 'cpm', 2 => 'click'];

    /** @var array<array-key, array<mixed>> the campaigns read, by ID: a connector is made for one turn, and asks for each once */
    private array $campaigns = [];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $this->signIn($session);
        // A report in a shape not understood is told as the account is connected, not at the first turn after.
        $this->day($session, CarbonImmutable::now(ConnectorDescription::of(TrafficConnector::TrafficHunt)->reportsIn)->toDateString(), []);

        return new ConnectorAccount('TrafficHunt account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $campaigns = $this->numbers($campaignIds, self::LARGEST_ID);

        return $campaigns === [] ? new SpendDayReport([], true) : $this->day($session, $networkDay, $campaigns);
    }

    /**
     * Every campaign of the account, held to the report's own total, and
     * those asked about kept.
     *
     * @param  list<string>  $campaignIds
     *
     * @throws ConnectorException
     */
    private function day(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $report = $this->json($this->authed($session, fn (PendingRequest $client): Response => $client->post(self::BASE.'/report/stats', [
            'dataBy' => ['CAMPAIGN_ID', 'CAMPAIGN', 'ADSPACE'],
            'statistics' => ['REVENUE', 'IMPRESSIONS', 'CLICKS'],
            'calculations' => [],
            'filters' => new stdClass,
            'startDate' => $networkDay,
            'endDate' => $networkDay,
        ])));

        // Held back by the network for now: nothing in it is the day's, and it is asked for again.
        if (($report['onHold'] ?? null) === true) {
            throw new ConnectorException(TrafficConnectorFailure::Unavailable);
        }

        $rows = [];

        foreach (StrictAnswer::rows($report['reports'] ?? null) as $row) {
            $campaign = StrictAnswer::id($row['campCode'] ?? null);
            $site = self::adSpace($row);
            $same = $rows[$campaign.'|'.$site] ?? ['amount' => '0', 'clicks' => 0, 'impressions' => 0];

            // An ad space reached through two feeds is one site.
            $rows[$campaign.'|'.$site] = [
                'campaign' => $campaign,
                'site' => $site,
                'zone' => '',
                'amount' => TrafficMoney::stored(TrafficMoney::of($same['amount'])->plus(TrafficMoney::of(StrictAnswer::amount($row['revenue'] ?? null)))),
                'clicks' => $same['clicks'] + StrictAnswer::count($row['clicks'] ?? null),
                'impressions' => $same['impressions'] + StrictAnswer::count($row['impressions'] ?? null),
            ];
        }

        // Every report has its totals: one without them is none, whatever its rows.
        return SpendDayReport::ofAccount(array_values($rows), StrictAnswer::amount($report['totals']['revenue'] ?? null), $campaignIds);
    }

    /**
     * The ad space of a row; none where it names a feed alone, whose cost is
     * then the campaign's own.
     *
     * @param  array<mixed>  $row
     *
     * @throws ConnectorException
     */
    private static function adSpace(array $row): string
    {
        return empty($row['aid']) && isset($row['feedLinkId']) ? '' : StrictAnswer::place($row, 'aid');
    }

    /** Everything but the devices: a campaign may be one for phones by its operating systems alone. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach ($this->numbers($campaignIds, self::LARGEST_ID) as $id) {
            try {
                $campaign = $this->campaign($session, $id);
            } catch (ConnectorException $exception) {
                if ($this->unknownCampaign($exception)) {
                    continue;
                }

                throw $exception;
            }

            // On Target Zones each ad space has a bid of its own, and a feed's or an exchange's campaign names a floor.
            $bids = ($campaign['orderType'] ?? null) === 'RON' && ($campaign['integrationType'] ?? null) === 'DEFAULT' && isset($campaign['offerPrice']);
            $bidModel = $bids ? self::BID_MODELS[$campaign['paytype'] ?? 0] ?? null : null;
            $bid = $bidModel === null ? null : TrafficMoney::stored(StrictAnswer::amount($campaign['offerPrice']), 6);

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: self::countries($campaign),
                format: self::FORMATS[$campaign['adFormat'] ?? ''] ?? null,
                bidModel: $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                // 0 is no limit.
                dailyBudget: StrictAnswer::dailyBudget($campaign, 'dailyBudget'),
            );
        }

        return $campaigns;
    }

    /**
     * Where a campaign is shown, none named being every country; not known for
     * one shown everywhere but in a few.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>|null
     */
    private static function countries(array $campaign): ?array
    {
        $countries = $campaign['countries'] ?? null;

        if (! is_array($countries) || ($countries !== [] && ($campaign['isCountriesInclude'] ?? null) !== true)) {
            return null;
        }

        $codes = array_map(fn (mixed $country): string => is_array($country) && is_string($country['code'] ?? null) ? strtoupper($country['code']) : '', $countries);

        return preg_grep('/\A[A-Z]{2}\z/', $codes) === $codes ? array_values(array_unique($codes)) : null;
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        if ($this->numbers([$campaignId], self::LARGEST_ID) === []) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $buys = $this->campaign($session, $campaignId)['orderType'] ?? null;

        if ($buys !== 'RON') {
            throw new ConnectorException($buys === 'PerSite' ? TrafficConnectorFailure::Unsupported : TrafficConnectorFailure::UnexpectedResponse);
        }

        $excluded = StrictAnswer::rows($this->json($this->outsideTheReport(fn (): Response => $this->get($session, '/campaign/'.$campaignId.'/exclude'))));

        return new CampaignBlockList(array_map(fn (array $adSpace): string => StrictAnswer::id($adSpace['id'] ?? null), $excluded));
    }

    /**
     * Added in one call and taken off in one each. The API has a third way,
     * whose `enabled` may be of the blacklist or of the campaign: these two
     * leave no doubt.
     */
    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        $removed = $this->eachInTurn(array_map(
            fn (string $id): callable => fn (): Response => $this->outsideTheReport(fn (): Response => $this->authed($session, fn (PendingRequest $client): Response => $client->delete(self::BASE.'/campaign/'.$campaignId.'/exclude/'.$id.'/remove'))),
            $remove,
        ));
        $added = $this->byHalvesWhereRefused(
            $this->numbers($add, self::LARGEST_ID),
            fn (array $ids): Response => $this->outsideTheReport(fn (): Response => $this->authed($session, fn (PendingRequest $client): Response => $client->post(self::BASE.'/campaign/exclude/'.$campaignId.'/adspaces', array_map(intval(...), $ids)))),
            self::AD_SPACES_A_CALL,
        );

        return [$added ?? $removed, null];
    }

    /** One of another account's is refused with a 422, as a password no longer good is, which is of no campaign (openSession()). */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected && in_array($exception->httpStatus, [404, 422], true);
    }

    /**
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function campaign(ConnectorSession $session, string $id): array
    {
        if (! isset($this->campaigns[$id])) {
            $campaign = $this->json($this->outsideTheReport(fn (): Response => $this->get($session, '/campaign/'.$id)));
            $this->campaigns[$id] = StrictAnswer::id($campaign['campCode'] ?? null) === $id ? $campaign : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return $this->campaigns[$id];
    }

    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->authed($session, fn (PendingRequest $client): Response => $client->get(self::BASE.$path));
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function withSession(ConnectorSession $session, callable $call): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $call($client->withHeaders(['sessionid' => (string) $session->get('session_token')])));
    }

    private function openSession(ConnectorSession $session): array
    {
        $typed = $session->get('password');

        // Before anything is sent or stored: the network asks for the MD5 alone, and nothing else is kept.
        if ($typed !== null) {
            $session->put('password_md5', md5($typed));
            $session->put('password', null);
        }

        try {
            $account = $this->json($this->call(fn (PendingRequest $client): Response => $client->post(self::BASE.'/auth/stat/login', [
                'login' => (string) $session->get('login'),
                'password' => (string) $session->get('password_md5'),
                'role' => 'ADVERTISER',
            ])));
        } catch (ConnectorException $exception) {
            // Whatever way it is refused — a wrong password is with a 422 — signing in takes nothing but the login and the password.
            throw $exception->failure === TrafficConnectorFailure::Rejected ? new ConnectorException(TrafficConnectorFailure::Auth, $exception->httpStatus) : $exception;
        }

        // An answer may leave the currency out: the panel opens every account in dollars, and shows every amount in them.
        if (! in_array($account['currency'] ?? null, [null, 'USD'], true)) {
            throw new ConnectorException(TrafficConnectorFailure::Currency);
        }

        return ['token' => StrictAnswer::id($account['token'] ?? null), 'seconds' => self::SESSION_SECONDS];
    }

    /** No limit is documented: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
