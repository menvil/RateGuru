<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * The API of Adnium, which AdZumo runs on too: one reference
 * (https://adnium.readme.io/reference, word for word at
 * adzumo.readme.io), two addresses. The key goes in the address, as `token`.
 * Spend from `stats/sites`, by campaign and site: its rows don't say their
 * day, so it is asked for one day at a time and held to what `stats/date`
 * says each campaign cost that day.
 *
 * A site is excluded and let back in a call each. No answer lists the
 * excluded sites: `is_excluded` stands beside a site's statistics, so only
 * the sites that sent something in the last days are spoken of
 * (CampaignBlockList::$named), and a change of any other stands as the
 * network took it.
 *
 * Not documented, so not used: what a campaign's read answers with, and how
 * a row of the statistics by zone names its zone (the reference shows the
 * one by site there). Not documented, and guessed: that a refused key is
 * answered as a missing one is, that a period without traffic has empty
 * `rows`, that a change is answered with JSON, and how often the API may be
 * called.
 *
 * Dollars: both networks' terms have an advertiser pay in them, and the API
 * names no currency. Unverified until checked on the owner's keys.
 */
final class AdniumConnector implements EditsBlockLists, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    /** How far back a campaign's sites are read for the excluded ones: the days the block rule judges a site by. */
    private const int DAYS_OF_SITES = 30;

    /** @param  string  $base  the network's API, without a slash at its end */
    public function __construct(
        private readonly TrafficConnector $network,
        private readonly string $base,
    ) {}

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $today = $this->today()->toDateString();
        $this->statistics($session, 'date', $today, $today);

        // The API says neither whose account the key opens nor its currency.
        return new ConnectorAccount($this->network->label().' account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        // An ID that is no number names no campaign of the network (campaignBlockList()).
        $campaigns = array_values(array_filter($campaignIds, 'ctype_digit'));

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        // By site first: a day still going on may cost more by the second call, never less, and is then not taken for whole.
        $sites = $this->statistics($session, 'sites', $networkDay, $networkDay);
        $costs = [];

        foreach ($this->statistics($session, 'date', $networkDay, $networkDay) as $campaign => $days) {
            foreach ($days as $row) {
                if (substr(StrictAnswer::id($row['created'] ?? null), 0, 10) !== $networkDay) {
                    throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
                }

                $costs[$campaign] = TrafficMoney::stored(TrafficMoney::of($costs[$campaign] ?? 0)->plus(TrafficMoney::of(StrictAnswer::amount($row['spend'] ?? null))));
            }
        }

        // A campaign whose sites cost something and that the day doesn't speak of would pass for one that cost nothing.
        foreach (array_diff_key($sites, $costs) as $rows) {
            if (array_any($rows, fn (array $row): bool => (float) StrictAnswer::amount($row['spend'] ?? null) > 0)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        return SpendDayReport::campaignByCampaign($campaigns, $costs, fn (string $campaign): array => array_map(fn (array $row): array => [
            'site' => StrictAnswer::id($row['site_id'] ?? null),
            'zone' => '',
            'amount' => StrictAnswer::amount($row['spend'] ?? null),
            'clicks' => StrictAnswer::count($row['clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['impressions'] ?? null),
        ], $sites[$campaign] ?? []));
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $today = $this->today();
        $named = [];
        $excluded = [];

        foreach ($this->statistics($session, 'sites', $today->subDays(self::DAYS_OF_SITES)->toDateString(), $today->toDateString(), $campaignId)[$campaignId] ?? [] as $row) {
            $site = $named[] = StrictAnswer::id($row['site_id'] ?? null);
            $is = $row['is_excluded'] ?? null;

            if (! is_bool($is)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            if ($is) {
                $excluded[] = $site;
            }
        }

        return new CampaignBlockList($excluded, named: $named);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // A site that came with a click as anything but a number is none of the network's: it isn't sent, and is on no list.
        [$add, $remove] = [array_filter($add, 'ctype_digit'), array_filter($remove, 'ctype_digit')];
        $taken = [];
        $calls = [];

        foreach (['include' => $remove, 'exclude' => $add] as $change => $sites) {
            foreach ($sites as $site) {
                $calls[] = function () use ($session, $campaignId, $site, $change, &$taken): Response {
                    $response = $this->send($session, 'PUT', "/advertiser/stats/{$campaignId}/site/{$site}/{$change}/");
                    $taken[] = $site;

                    return $response;
                };
            }
        }

        $status = $this->eachInTurn($calls);
        $now = $this->campaignBlockList($session, $campaignId, $level);

        // A site the statistics don't speak of stands as the network answered the call.
        return [$status, [...$now->refs, ...array_values(array_filter(
            [...array_intersect($add, $taken), ...array_diff($remove, $taken)],
            fn (string $site): bool => $now->leavesOpen($site),
        ))]];
    }

    /**
     * A report's rows, by campaign. Of every campaign unless one is named:
     * the network isn't said to answer for the others when one of a list —
     * made up in a click, deleted — is none of its own.
     *
     * @param  'date'|'sites'  $by
     * @return array<array-key, list<array<mixed>>>
     *
     * @throws ConnectorException
     */
    private function statistics(ConnectorSession $session, string $by, string $from, string $to, string $campaigns = 'all'): array
    {
        $answer = $this->json($this->send($session, 'GET', "/advertiser/stats/{$by}/", ['from' => $from, 'to' => $to, 'campaigns' => $campaigns]));
        $rows = [];

        foreach (StrictAnswer::rows($answer['rows'] ?? null) as $campaign) {
            foreach (StrictAnswer::rows($campaign) as $row) {
                $rows[StrictAnswer::id($row['campaign_id'] ?? null)][] = $row;
            }
        }

        return $rows;
    }

    /**
     * A call, its answer JSON that says no error: the API refuses with HTTP
     * 200, `{"error":1,"message":"Authentication is required, please provide
     * a valid API token"}`. A message about the key, or about the address
     * the call came from — AdZumo takes calls from those it was told of —
     * needs the administrator.
     *
     * @param  array<string, string>  $query
     *
     * @throws ConnectorException
     */
    private function send(ConnectorSession $session, string $method, string $path, array $query = []): Response
    {
        $response = $this->call(fn (PendingRequest $client): Response => $client
            ->withQueryParameters(['token' => (string) $session->get('api_key'), ...$query])
            ->send($method, $this->base.$path));
        $answer = $this->json($response);

        if (! empty($answer['error'])) {
            $message = is_string($answer['message'] ?? null) ? $answer['message'] : '';

            throw new ConnectorException(preg_match('/authenticat|authori[sz]|token|api key|\bip\b/i', $message) === 1 ? TrafficConnectorFailure::Auth : TrafficConnectorFailure::Rejected, $response->status());
        }

        return $response;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(ConnectorDescription::of($this->network)->reportsIn);
    }

    /** Neither network writes a limit: two calls a second at most, so 200 sites blocked at once, a call each, are still out within minutes. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
