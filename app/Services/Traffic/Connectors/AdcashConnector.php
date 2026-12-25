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
 * Adcash's two APIs for advertisers, as its help describes them
 * (support.adcash.com: "Advertiser Reporting API v.2" and the pages of
 * "Client API"; the full reference is closed to a reader without an
 * account). Each has a token of its own, exchanged for a session of 15
 * minutes: the one says what a day cost by campaign and zone, the other what
 * a campaign is and which zones it excludes.
 *
 * A zone is what Adcash calls one, not its "source", which is a zone on one
 * system and browser. Its days are Paris ones; an answer names its time
 * zone, its currency and the days it is of, and is held to them.
 *
 * Left out, for what the help doesn't say: a budget, of a day or of the
 * whole campaign, and the bids, one for each country and quality of traffic.
 * Taken for likely: that a row names its zone under `zone`, as it does its
 * campaign under `campaign`; that a campaign's targeting is read where it is
 * changed; and that a change is sent with nothing around its fields.
 *
 * An account is in euros or in dollars, chosen as it is opened: dollars
 * only. Unverified until checked on real tokens.
 */
final class AdcashConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;
    use SignsInForASession;

    private const array APIS = [
        'reporting' => 'https://adcash.myadcash.com/api/v2',
        'client' => 'https://adcash.myadcash.com/client-api/v1',
    ];

    /** Rows of a day's report asked for at a time: the most it gives isn't written. */
    private const int PAGE = 100;

    /** Pages a day may take before the answer is taken for one that never ends. */
    private const int MOST_PAGES = 300;

    /** What a campaign is targeted by, by its `type_id`. */
    private const int ZONES = 41;

    private const int COUNTRIES = 99;

    /** What a campaign shows, by its `creative_type_ids`. */
    private const array FORMATS = [38 => 'In-page push', 40 => 'Popunder', 41 => 'Interstitial', 42 => 'Banner', 43 => 'Video'];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        self::holdToDollars($this->ask($session, '/advertisers/balance')['currency'] ?? null);
        // The other token, and the time zone of its days.
        $this->report($session, CarbonImmutable::now(self::daysIn())->toDateString(), 0);

        // Neither API says whose account a token opens.
        return new ConnectorAccount('Adcash account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        // An ID that is no number names no campaign of the network (targetings()).
        $campaigns = array_values(array_filter($campaignIds, 'ctype_digit'));

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $rows = [];
        $read = 0;

        for ($page = 1; ; $page++) {
            $report = $this->report($session, $networkDay, $read);
            $read += count($report['rows']);

            foreach ($report['rows'] as $row) {
                $campaign = StrictAnswer::id($row['campaign'] ?? null);
                $zone = StrictAnswer::id($row['zone'] ?? null);
                // By what it is of: rows that cost the same may change places from page to page, and come twice.
                $rows["{$campaign}|{$zone}"] = [
                    'campaign' => $campaign,
                    'site' => '',
                    'zone' => $zone,
                    'amount' => StrictAnswer::amount($row['spending'] ?? null),
                    'clicks' => StrictAnswer::count($row['clicks'] ?? null),
                    'impressions' => StrictAnswer::count($row['impressions'] ?? null),
                ];
            }

            if ($read >= $report['total']) {
                break;
            }

            // Fewer rows than it says there are, and no more to come: a page is missing.
            if ($report['rows'] === [] || $page === self::MOST_PAGES) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        return new SpendDayReport(
            array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaigns, true))),
            count($rows) === $report['total'],
        );
    }

    public function campaignDetails(): array
    {
        return [TrafficCampaignDetail::Name, TrafficCampaignDetail::Format, TrafficCampaignDetail::Countries];
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach (array_filter($campaignIds, 'ctype_digit') as $id) {
            // A campaign the network doesn't know — deleted there, a typo, a forged click — is left out.
            try {
                $campaign = $this->ask($session, '/campaigns/'.$id);
                $targetings = $this->targetings($session, $id);
            } catch (ConnectorException $exception) {
                if ($this->unknownCampaign($exception)) {
                    continue;
                }

                throw $exception;
            }

            if (StrictAnswer::id($campaign['id'] ?? null) !== $id) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $formats = array_map(fn (mixed $type): ?string => is_int($type) ? self::FORMATS[$type] ?? null : null, (array) ($campaign['creative_type_ids'] ?? []));

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: self::countries($targetings),
                format: $formats === [] || in_array(null, $formats, true) ? null : implode(', ', $formats),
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
        $excluded = [];

        foreach ($this->targetings($session, $campaignId) as $targeting) {
            if ($targeting['type_id'] !== self::ZONES) {
                continue;
            }

            if ($targeting['action'] === 'INCLUDE') {
                throw new ConnectorException(TrafficConnectorFailure::Unsupported);
            }

            // One excluded in a country alone, as Adcash's own rules may do it, runs on in the others.
            if (! isset($targeting['country_code'])) {
                $excluded = [...$excluded, ...array_map(StrictAnswer::id(...), array_values($targeting['rules']))];
            }
        }

        return new CampaignBlockList($excluded);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        $calls = [];

        // A zone, or a source, which is one with two numbers more. What is neither came with a click made up, and would get the rest refused with it.
        foreach (['DELETE' => $remove, 'POST' => preg_grep('/\A\d{1,20}(-\d{1,20}){0,2}\z/', $add) ?: []] as $method => $zones) {
            if ($zones !== []) {
                $calls[] = fn (): Response => $this->send($session, 'client', $method, "/campaigns/{$campaignId}/targetings", ['type_id' => self::ZONES, 'action' => 'EXCLUDE', 'rules' => array_values($zones)]);
            }
        }

        return [$this->eachInTurn($calls), null];
    }

    /**
     * What a campaign is targeted by: rules to include or to exclude, of one
     * kind each, for one country or for all.
     *
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function targetings(ConnectorSession $session, string $campaignId): array
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $targetings = StrictAnswer::rows($this->ask($session, "/campaigns/{$campaignId}/targetings"));

        foreach ($targetings as $targeting) {
            if (! is_int($targeting['type_id'] ?? null) || ! in_array($targeting['action'] ?? null, ['INCLUDE', 'EXCLUDE'], true) || ! is_array($targeting['rules'] ?? null)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        return $targetings;
    }

    /**
     * Where a campaign is shown: the countries it includes, or every one where
     * it names none.
     *
     * @param  list<array<mixed>>  $targetings
     * @return list<string>|null
     */
    private static function countries(array $targetings): ?array
    {
        $codes = [];

        foreach ($targetings as $targeting) {
            if ($targeting['type_id'] !== self::COUNTRIES) {
                continue;
            }

            if ($targeting['action'] !== 'INCLUDE' || preg_grep('/\A[A-Z]{2}\z/', $targeting['rules']) !== $targeting['rules']) {
                return null;
            }

            $codes = [...$codes, ...array_values($targeting['rules'])];
        }

        return array_values(array_unique($codes));
    }

    /**
     * A page of the day's report, of every campaign of the account: an ID made
     * up in a click never gets the day refused.
     *
     * @return array{rows: list<array<mixed>>, total: int} its rows, and how many the day has
     *
     * @throws ConnectorException when it is of another day, time zone or currency
     */
    private function report(ConnectorSession $session, string $networkDay, int $offset): array
    {
        $answer = $this->json($this->send($session, 'reporting', 'GET', '/advertisers/reports?'.http_build_query([
            'start_date' => $networkDay,
            'end_date' => $networkDay,
            'group_by' => 'campaign,zone',
            'sort_by' => '-spending',
            'limit' => self::PAGE,
            'offset' => $offset,
        ])));
        $meta = self::part($answer, 'meta');
        $asked = self::part($meta, 'query');
        self::holdToDollars($meta['currency'] ?? null);

        if ([$asked['start_date'] ?? null, $asked['end_date'] ?? null, $meta['timezone'] ?? null] !== [$networkDay, $networkDay, self::daysIn()]) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return [
            'rows' => StrictAnswer::rows(self::part($answer, 'data')['rows'] ?? null),
            'total' => StrictAnswer::count(self::part($meta, 'pagination')['total'] ?? null),
        ];
    }

    /** @throws ConnectorException */
    private static function holdToDollars(mixed $currency): void
    {
        if (strtoupper(StrictAnswer::id($currency)) !== 'USD') {
            throw new ConnectorException(TrafficConnectorFailure::Currency);
        }
    }

    private static function daysIn(): string
    {
        return ConnectorDescription::of(TrafficConnector::Adcash)->reportsIn;
    }

    /**
     * What the Client API answers with, all of it under `data`.
     *
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function ask(ConnectorSession $session, string $path): array
    {
        return self::part($this->json($this->send($session, 'client', 'GET', $path)), 'data');
    }

    /**
     * @param  array<mixed>  $answer
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private static function part(array $answer, string $name): array
    {
        return is_array($answer[$name] ?? null) ? $answer[$name] : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * A call to one of the two APIs, in the session of that one: each is kept
     * apart, under the name of its API.
     *
     * @param  'reporting'|'client'  $api
     * @param  array<string, mixed>|null  $body
     *
     * @throws ConnectorException
     */
    private function send(ConnectorSession $session, string $api, string $method, string $path, ?array $body = null): Response
    {
        $own = new ConnectorSession([
            'api' => $api,
            'api_token' => $session->get($api.'_token'),
            'session_token' => $session->get($api.'_session_token'),
            'session_expires_at' => $session->get($api.'_session_expires_at'),
        ]);

        try {
            return $this->authed($own, fn (PendingRequest $client): Response => $client->send($method, self::APIS[$api].$path, $body === null ? [] : ['json' => $body]));
        } finally {
            if ($own->changed()) {
                $session->put($api.'_session_token', $own->get('session_token'));
                $session->put($api.'_session_expires_at', $own->get('session_expires_at'));
            }
        }
    }

    private function openSession(ConnectorSession $session): array
    {
        try {
            $answer = $this->json($this->call(fn (PendingRequest $client): Response => $client->post(self::APIS[(string) $session->get('api')].'/auth/token', ['api_token' => (string) $session->get('api_token')])));
        } catch (ConnectorException $exception) {
            // A token of the wrong form is no good either.
            throw $exception->httpStatus === 400 ? new ConnectorException(TrafficConnectorFailure::Auth, 400) : $exception;
        }

        $opened = self::part($answer, 'data');

        return ['token' => StrictAnswer::id($opened['access_token'] ?? null), 'seconds' => StrictAnswer::count($opened['expires_in'] ?? null)];
    }

    /** 60 calls a minute for each token. */
    private function pauseBetweenCalls(): int
    {
        return 1_100;
    }
}
