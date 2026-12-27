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

/**
 * EroAdvertising's API for advertisers (https://www.eroadvertising.com/api/,
 * its manual of 29 pages): a `hash` the account manager gives, sent with
 * every call, from an address told to them, 100 calls an hour. A day comes by
 * campaign in one report, then each campaign that cost something by ad space.
 * Amounts are in cents of the account's currency, which every report names: an
 * account in euros is refused.
 *
 * Almost every call wants the type of ad (`adtype`), and a campaign's isn't
 * told but by the list it is in, a list for each type.
 *
 * Ad spaces are blocked by filters: of the whole account, of a type of ad, or
 * of the campaigns they name. Only the last are read and written. RateGuru
 * adds to the one that names the campaign alone, or makes it; what is let go
 * comes off each that names the campaign, others beside it or not. A CPM
 * campaign lists the spaces it buys, and is left alone.
 *
 * Not documented: the time zone of a day, taken for the Netherlands', where
 * the network comes from; how an account without a filter is answered; and in
 * what words, but for a wrong hash and too many calls, a call is refused.
 * Unverified until checked on the owner's hash.
 */
final class EroAdvertisingConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://userpanel.eroadvertising.com/apitool/advertiser';

    /** The types of ad shown wherever they are taken, and blocked by filters. */
    private const array RUN_OF_NETWORK = ['popads' => 'Popunder', 'redirects' => 'Redirect', 'bannerads' => 'Banner', 'nativeads' => 'Native', 'videoads' => 'Video', 'fullpageads' => 'Full page', 'textads' => 'Text'];

    /** Ads bought for the ad spaces a campaign lists. */
    private const string BY_SPACE = 'cpmads';

    /** How "there is none" is told from any other refusal (ConnectorException::$httpStatus): the network answers it as an error. */
    private const int NOTHING = 204;

    /** @var array<string, array<array-key, string>> the campaigns of each type of ad, their names by ID, read once a turn */
    private array $campaigns = [];

    /** @var array<array-key, array{campaigns: list<string>, spaces: list<string>}>|null the filters at work, by ID, until one is changed */
    private ?array $filters = null;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $today = CarbonImmutable::now(ConnectorDescription::of(TrafficConnector::EroAdvertising)->reportsIn);

        try {
            $this->statistics($session, 'sumstats', $today->subDays(30)->toDateString(), $today->toDateString(), ['dategroup' => 'summary']);
        } catch (ConnectorException $exception) {
            // The first call from an address it wasn't told of is refused, in words it doesn't document.
            throw $exception->failure === TrafficConnectorFailure::Rejected ? new ConnectorException(TrafficConnectorFailure::Auth, $exception->httpStatus) : $exception;
        }

        return new ConnectorAccount('EroAdvertising account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        $day = $this->day($this->statistics($session, 'sumcampaignstats', $networkDay, $networkDay, ['dategroup' => 'day']), $networkDay);

        return SpendDayReport::campaignByCampaign($campaignIds, array_column($day, 'cost', 'id'), function (string $id) use ($session, $networkDay, $day): array {
            ['type' => $type, 'cost' => $cost] = array_column($day, null, 'id')[$id];

            return match (true) {
                $type === self::BY_SPACE => $this->spaces($id, $this->statistics($session, 'cpmstatsdetails', $networkDay, $networkDay, ['campaignid' => $id])),
                isset(self::RUN_OF_NETWORK[$type]) => $this->spaces($id, $this->statistics($session, 'ronstatsdetails', $networkDay, $networkDay, ['adtype' => $type, 'campaignid' => $id])),
                // An ad space rented for a time has no report of its own.
                default => [['site' => '', 'zone' => '', 'amount' => $cost, 'clicks' => null, 'impressions' => null]],
            };
        });
    }

    /**
     * What each campaign cost in a day, and its type of ad.
     *
     * @param  array<mixed>  $report
     * @return list<array{id: string, type: string, cost: string}>
     *
     * @throws ConnectorException
     */
    private function day(array $report, string $networkDay): array
    {
        if ($report === []) {
            return [];
        }

        $days = $report['stats'] ?? null;
        $types = $days[$networkDay]['items'] ?? [];

        // A date it can't read is answered with today's figures.
        if (! is_array($days) || array_diff(array_keys($days), [$networkDay]) !== [] || ! is_array($types)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $campaigns = [];
        $left = TrafficMoney::of($this->dollars($report['total'] ?? null));

        foreach ($types as $type => $found) {
            foreach (StrictAnswer::rows($found) as $campaign) {
                $campaigns[] = $row = ['id' => StrictAnswer::id($campaign['campaignid'] ?? null), 'type' => (string) $type, 'cost' => $this->dollars($campaign['total'] ?? null)];
                $left = $left->minus(TrafficMoney::of($row['cost']));
            }
        }

        // The day costs more than the campaigns read from it, or one campaign is there twice: its shape isn't the one documented.
        if ($left->abs()->isGreaterThanOrEqualTo('0.01') || count(array_unique(array_column($campaigns, 'id'))) !== count($campaigns)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return $campaigns;
    }

    /**
     * A campaign's day by ad space, the ads it showed there added up.
     *
     * @param  array<mixed>  $report
     * @return list<array{site: string, zone: string, amount: string, clicks: int|null, impressions: int|null}>
     *
     * @throws ConnectorException
     */
    private function spaces(string $campaignId, array $report): array
    {
        $spaces = [];

        foreach (StrictAnswer::rows($report) as $row) {
            if (StrictAnswer::id($row['campaignid'] ?? null) !== $campaignId) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $space = StrictAnswer::id($row['spaceid'] ?? null);
            $same = $spaces[$space] ?? ['amount' => '0', 'clicks' => 0, 'impressions' => 0];
            $spaces[$space] = [
                'site' => '',
                'zone' => $space,
                'amount' => TrafficMoney::stored(TrafficMoney::of($same['amount'])->plus(TrafficMoney::of($this->dollars($row['paid'] ?? null)))),
                'clicks' => $same['clicks'] + StrictAnswer::count($row['clicks'] ?? null),
                'impressions' => $same['impressions'] + StrictAnswer::count($row['views'] ?? null),
            ];
        }

        return array_values($spaces);
    }

    /** The rest isn't told: countries and the daily budget by no call, a bid by each ad for itself. */
    public function campaignDetails(): array
    {
        return [TrafficCampaignDetail::Name, TrafficCampaignDetail::Format];
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach ($campaignIds as $id) {
            // A campaign the network doesn't know — deleted there, a typo, a forged click — is left out.
            if (($campaign = $this->campaign($session, $id)) !== null) {
                $campaigns[] = new NetworkCampaign(
                    id: $id,
                    name: $campaign['name'],
                    format: self::RUN_OF_NETWORK[$campaign['type']] ?? 'CPM',
                );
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
        $campaign = $this->campaign($session, $campaignId) ?? throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);

        if ($campaign['type'] === self::BY_SPACE) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        $filters = array_filter($this->filters($session), fn (array $filter): bool => in_array($campaignId, $filter['campaigns'], true));

        return new CampaignBlockList(array_values(array_unique(array_merge(...array_column($filters, 'spaces')))), ['type' => $campaign['type'], 'filters' => $filters]);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        /** @var array{type: string, filters: array<array-key, array{campaigns: list<string>, spaces: list<string>}>} $from */
        $from = $list->from;
        // The network's IDs are numbers, and 0 is none: anything else came with a click made up. It is not sent, and is on no list.
        $add = array_values(preg_grep('/\A[1-9]\d*\z/', $add) ?: []);
        $own = array_find_key($from['filters'], fn (array $filter): bool => $filter['campaigns'] === [$campaignId]);
        $saved = null;
        $calls = [];

        foreach ($from['filters'] as $id => $filter) {
            $let = array_values(array_intersect($filter['spaces'], $remove));

            if ($let !== []) {
                $calls[] = fn (): Response => $this->send($session, '/adspaceblockfilters/remove', ['id' => (string) $id, 'spaceids' => implode(',', $let)]);
            }
        }

        if ($add !== []) {
            $calls[] = function () use ($session, $campaignId, $from, $own, $add, &$saved): Response {
                $response = $own !== null
                    ? $this->send($session, '/adspaceblockfilters/append', ['id' => (string) $own, 'spaceids' => implode(',', $add)])
                    : $this->send($session, '/adspaceblockfilters/save', ['title' => site_name().' '.$campaignId, 'adtype' => $from['type'], 'isactive' => '1', 'spaceids' => implode(',', $add), 'campaignids' => $campaignId]);
                $saved = $response->json('data');

                return $response;
            };
        }

        $status = $this->eachInTurn($calls);

        // An hour has few calls: what was added is judged by the filter as the network answers with it, and only what was taken off, which it
        // answers with a count, by the filters read again.
        if ($remove !== [] || ! is_array($saved) || ! isset($saved['id'], $saved['spaceids'])) {
            $this->filters = null;

            return [$status, null];
        }

        $spaces = array_values(array_unique([...$own === null ? [] : $from['filters'][$own]['spaces'], ...$this->numbers($saved['spaceids'])]));
        $this->filters[StrictAnswer::id($saved['id'])] = ['campaigns' => [$campaignId], 'spaces' => $spaces];

        return [$status, array_values(array_unique([...$list->refs, ...$spaces]))];
    }

    /**
     * The filters at work that name campaigns. One of the whole account, or of
     * a type of ad, names none: `0`.
     *
     * @return array<array-key, array{campaigns: list<string>, spaces: list<string>}>
     *
     * @throws ConnectorException
     */
    private function filters(ConnectorSession $session): array
    {
        if ($this->filters === null) {
            $filters = [];

            foreach (StrictAnswer::rows($this->read($session, '/adspaceblockfilters/getlist', ['isactive' => '1'])['data'] ?? []) as $filter) {
                $filters[StrictAnswer::id($filter['id'] ?? null)] = ['campaigns' => $this->numbers($filter['campaignids'] ?? null), 'spaces' => $this->numbers($filter['spaceids'] ?? null)];
            }

            $this->filters = $filters;
        }

        return $this->filters;
    }

    /**
     * IDs in a line, "259312,343242"; "0" is none.
     *
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function numbers(mixed $line): array
    {
        if (! is_string($line) || preg_match('/\A(\d+(\s*,\s*\d+)*)?\z/', trim($line)) !== 1) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $line)), fn (string $id): bool => (int) $id !== 0));
    }

    /**
     * A campaign, looked for in the list of each type of ad.
     *
     * @return array{type: string, name: string|null}|null
     *
     * @throws ConnectorException
     */
    private function campaign(ConnectorSession $session, string $id): ?array
    {
        foreach (ctype_digit($id) ? [...array_keys(self::RUN_OF_NETWORK), self::BY_SPACE] : [] as $type) {
            $this->campaigns[$type] ??= $this->campaignsOf($session, $type);

            if (isset($this->campaigns[$type][$id])) {
                return ['type' => $type, 'name' => $this->campaigns[$type][$id] === '' ? null : $this->campaigns[$type][$id]];
            }
        }

        return null;
    }

    /**
     * @return array<array-key, string>
     *
     * @throws ConnectorException
     */
    private function campaignsOf(ConnectorSession $session, string $type): array
    {
        try {
            $campaigns = $this->read($session, '/roncampaigns/getlist', ['adtype' => $type])['data'] ?? [];
        } catch (ConnectorException $exception) {
            // "In case there is no data an Error will be given."
            if ($exception->failure === TrafficConnectorFailure::Rejected) {
                return [];
            }

            throw $exception;
        }

        $names = [];

        foreach (StrictAnswer::rows($campaigns) as $campaign) {
            $names[StrictAnswer::id($campaign['id'] ?? null)] = (string) ($campaign['name'] ?? '');
        }

        return $names;
    }

    /**
     * What a report holds, in dollars; nothing where the network has nothing to report.
     *
     * @param  array<string, string>  $parameters
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function statistics(ConnectorSession $session, string $report, string $from, string $to, array $parameters): array
    {
        $answer = $this->read($session, '/stats/'.$report, ['datestart' => $from, 'dateend' => $to, ...$parameters]);

        if ($answer === []) {
            return [];
        }

        if (strtolower(StrictAnswer::id($answer['currency'] ?? null)) !== 'usd') {
            throw new ConnectorException(TrafficConnectorFailure::Currency);
        }

        return $answer['data'];
    }

    /**
     * What a call is answered with, `data` an array; nothing where the
     * network answers that it has none.
     *
     * @param  array<string, string>  $parameters
     * @return array{data: array<mixed>, ...}|array{}
     *
     * @throws ConnectorException
     */
    private function read(ConnectorSession $session, string $function, array $parameters): array
    {
        try {
            $answer = $this->json($this->send($session, $function, $parameters));
        } catch (ConnectorException $exception) {
            return $exception->httpStatus === self::NOTHING ? [] : throw $exception;
        }

        return is_array($answer['data'] ?? null) ? $answer : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * A call, answered with `success` 1, or why it wasn't: a refusal comes
     * with HTTP 200, `{"success":0,"errors":["No secure hash given"]}`, by the
     * documentation each an object with its `message`, and one too many as
     * `{"error":[{"errcode":4,"errmsg":"Too many API calls."}],"data":null}`.
     * The hash is sent in the body, where no log of addresses has it.
     *
     * @param  array<string, string>  $parameters
     *
     * @throws ConnectorException
     */
    private function send(ConnectorSession $session, string $function, array $parameters): Response
    {
        $response = $this->call(fn (PendingRequest $client): Response => $client->asForm()->post(self::BASE.$function, ['hash' => (string) $session->get('hash'), ...$parameters]));
        $answer = $this->json($response);

        if (in_array($answer['success'] ?? null, [1, '1', true], true)) {
            return $response;
        }

        $said = $answer['errors'] ?? $answer['error'] ?? null;
        $words = $said === null ? null : (string) json_encode($said);

        throw match (true) {
            $words === null => new ConnectorException(TrafficConnectorFailure::UnexpectedResponse, $response->status()),
            preg_match('/too many|limit/i', $words) === 1 => new ConnectorException(TrafficConnectorFailure::RateLimited, $response->status()),
            preg_match('/hash|\bip\b|ip.?address|whitelist|login/i', $words) === 1 => new ConnectorException(TrafficConnectorFailure::Auth, $response->status()),
            preg_match('/\bno\b.*\b(data|stat|result|record|filter|campaign)|\bnot? found/i', $words) === 1 => new ConnectorException(TrafficConnectorFailure::Rejected, self::NOTHING),
            default => new ConnectorException(TrafficConnectorFailure::Rejected, $response->status()),
        };
    }

    /** "The amounts are always in cents." */
    private function dollars(mixed $cents): string
    {
        return TrafficMoney::stored(TrafficMoney::of(StrictAnswer::amount($cents))->multipliedBy('0.01'));
    }

    /** 100 calls an hour, however fast. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
