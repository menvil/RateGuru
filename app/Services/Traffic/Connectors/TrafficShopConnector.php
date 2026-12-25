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
 * TrafficShop's API for advertisers
 * (https://api.trafficshop.com/docs/advertisers/): a key that doesn't end. A
 * day's spend is one report of the whole account by campaign and site, in the
 * time zone asked for, TrafficShop's own.
 *
 * A site has two names there: a number, by which the report counts it, and a
 * domain, by which it is blocked. A click brings both, so the spend is filed
 * by the number, as a zone's, and the site is its domain: a number is one
 * domain's, and the domain's spend is that of its visits. The report's own
 * `referrerDomain` isn't used: it is where the visitor came from, kept for 30
 * days and hidden by some.
 *
 * Domains are blocked by black lists that have a name and are attached to
 * campaigns, several to one or one to several. The API adds to a list and
 * takes off it, but can't attach one: a campaign without any blocks nothing
 * until its owner attaches one in the panel.
 *
 * "In our system we use USD" (its FAQ on payments), so an account is one in
 * dollars. The documentation shows a campaign's `targeting` in braces that
 * don't match, read as an object. Not documented: how many calls it takes.
 * Unverified until checked on the owner's key.
 */
final class TrafficShopConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://api.trafficshop.com/v1/advertisers';

    private const array DIMENSIONS = ['campaignId', 'siteId'];

    private const array METRICS = ['impressions', 'clicks', 'spent'];

    /** Rows of a report asked for at a time: what the network gives when it isn't asked. */
    private const int ROWS = 1000;

    /** Pages a day may take before the answer is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** Domains of a list asked for at a time; the network may give fewer. */
    private const int DOMAINS = 100;

    /** @var array<string, list<string>> the domains of each list read, by its ID, until it is changed: campaigns share them */
    private array $domains = [];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        return new ConnectorAccount(StrictAnswer::id($this->get($session, '/me')['advertiser']['login'] ?? null), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        $timezone = ConnectorDescription::of(TrafficConnector::TrafficShop)->reportsIn;
        $rows = [];
        $total = null;

        for ($page = 1; ; $page++) {
            // Every campaign of the account, not only those asked about: an ID made up in a click never gets the day refused.
            $report = $this->get($session, '/analytics', [
                'start-date' => $networkDay,
                'end-date' => $networkDay,
                'dimensions' => implode(',', self::DIMENSIONS),
                'metrics' => implode(',', self::METRICS),
                'sort' => implode(',', self::DIMENSIONS),
                'start-index' => count($rows),
                'max-results' => self::ROWS,
                'timezone' => $timezone,
            ]);
            $found = $this->rows($report);
            $rows = [...$rows, ...$found];
            $total ??= $report['totalsForAllResults']['spent'] ?? null;

            if (count($rows) >= StrictAnswer::count($report['totalResults'] ?? null)) {
                break;
            }

            // Fewer rows than it says there are, and no more to come: a page is missing.
            if ($found === [] || $page === self::MOST_PAGES) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        $sum = array_sum(array_map(fn (array $row): float => (float) $row['amount'], $rows));
        $closed = CarbonImmutable::parse($networkDay, $timezone)->addDay()->isPast();
        $tolerance = $closed ? 0.01 : max(0.01, $sum * 0.01);

        return new SpendDayReport(
            array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaignIds, true))),
            $rows === [] || (is_numeric($total) && abs((float) $total - $sum) <= $tolerance),
        );
    }

    /**
     * The rows of a report: values alone, in the order its headers name them.
     *
     * @param  array<mixed>  $report
     * @return list<array{campaign: string, site: string, zone: string, amount: string, clicks: int|null, impressions: int|null}>
     *
     * @throws ConnectorException
     */
    private function rows(array $report): array
    {
        $columns = [...self::DIMENSIONS, ...self::METRICS];
        $rows = StrictAnswer::rows($report['rows'] ?? null);

        if ($rows !== [] && array_column(StrictAnswer::rows($report['columnHeaders'] ?? null), 'name') !== $columns) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return array_map(function (array $values) use ($columns): array {
            if (count($values) !== count($columns)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $row = array_combine($columns, $values);

            return [
                'campaign' => StrictAnswer::id($row['campaignId']),
                'site' => '',
                'zone' => StrictAnswer::id($row['siteId']),
                'amount' => StrictAnswer::amount($row['spent']),
                'clicks' => StrictAnswer::count($row['clicks']),
                'impressions' => StrictAnswer::count($row['impressions']),
            ];
        }, $rows);
    }

    /** No budget: the API doesn't give it. Nor the devices, which only the word for a campaign's type may say. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices, TrafficCampaignDetail::DailyBudget]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach ($campaignIds as $id) {
            // A campaign the network doesn't know — deleted there, a typo, a forged click — is left out.
            try {
                $answer = $this->campaign($session, $id);
            } catch (ConnectorException $exception) {
                if ($this->unknownCampaign($exception)) {
                    continue;
                }

                throw $exception;
            }

            $campaign = $answer['campaign'] ?? null;

            if (! is_array($campaign) || StrictAnswer::id($campaign['id'] ?? null) !== $id) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $countries = $answer['targeting']['countries'] ?? null;
            $bidModel = match ($campaign['cost_model'] ?? null) {
                'cpm' => 'cpm',
                'cpc' => 'click',
                default => null,
            };
            // A campaign that bids by its groups has none of its own.
            $bid = $bidModel === null || ! isset($campaign['bid']) ? null : TrafficMoney::stored(StrictAnswer::amount($campaign['bid']), 6);

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: $countries === null ? null : array_map(fn (array $country): string => strtoupper(StrictAnswer::id($country['code'] ?? null)), StrictAnswer::rows($countries)),
                // As the network names it: "mobile_banner" is "Mobile banner".
                format: is_string($campaign['type'] ?? null) ? ucfirst(str_replace('_', ' ', $campaign['type'])) : null,
                bidModel: $bid === null ? null : $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
            );
        }

        return $campaigns;
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        $filters = array_map(
            fn (array $filter): array => ['id' => StrictAnswer::id($filter['id'] ?? null), 'type' => $filter['type'] ?? null],
            StrictAnswer::rows($this->campaign($session, $campaignId)['targeting']['domain_filters'] ?? null),
        );
        $types = array_unique(array_column($filters, 'type'));

        if (in_array('whitelist', $types, true)) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        if (array_diff($types, ['blacklist']) !== []) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $lists = [];

        foreach ($filters as $filter) {
            $lists[$filter['id']] = $this->domains($session, $filter['id']);
        }

        return new CampaignBlockList(array_values(array_unique(array_merge(...array_values($lists)))), $lists);
    }

    /** What is added goes on the first of the campaign's lists, and what is taken off comes off each that holds it. */
    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        /** @var array<array-key, list<string>> $lists */
        $lists = $list->from;
        // A site that came with a click as anything but a domain is not sent, and is not on the list read.
        $add = array_values(preg_grep('/\A[^\s\/:@,]+\.[^\s\/:@,]+\z/u', $add) ?: []);

        if ($add !== [] && $lists === []) {
            throw new ConnectorException(TrafficConnectorFailure::NoList);
        }

        $calls = [];

        foreach ($lists as $id => $domains) {
            $calls[] = $this->change($session, (string) $id, 'delete', array_values(array_intersect($domains, $remove)));
        }

        if ($add !== []) {
            $calls[] = $this->change($session, (string) array_key_first($lists), 'add', $add);
        }

        return [$this->eachInTurn(array_filter($calls)), null];
    }

    /**
     * @param  'add'|'delete'  $change
     * @param  list<string>  $domains
     * @return (callable(): Response)|null
     */
    private function change(ConnectorSession $session, string $listId, string $change, array $domains): ?callable
    {
        return $domains === [] ? null : function () use ($session, $listId, $change, $domains): Response {
            unset($this->domains[$listId]);

            return $this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_key'))
                ->put(self::BASE.'/domain_filters/blacklist/'.rawurlencode($listId).'/domains/'.$change, ['domains' => $domains]));
        };
    }

    /**
     * Every domain of a black list, page by page.
     *
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function domains(ConnectorSession $session, string $listId): array
    {
        if (isset($this->domains[$listId])) {
            return $this->domains[$listId];
        }

        $domains = [];

        for ($page = 1; ; $page++) {
            $answer = $this->get($session, '/domain_filters/blacklist/'.rawurlencode($listId).'/domains', ['page' => $page, 'limit' => self::DOMAINS]);
            $found = is_array($answer['domains'] ?? null) ? array_values(array_map(StrictAnswer::id(...), $answer['domains'])) : null;
            $total = StrictAnswer::count($answer['total'] ?? null);

            // The first page given again for the second, or a page with nothing on it, is a list not read whole.
            if ($found === null || StrictAnswer::count($answer['current_page'] ?? null) !== $page || ($found === [] && count($domains) < $total)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $domains = [...$domains, ...$found];

            if (count($domains) >= $total) {
                return $this->domains[$listId] = $domains;
            }
        }
    }

    /** @return array<mixed> */
    private function campaign(ConnectorSession $session, string $id): array
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($id)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        return $this->get($session, '/campaigns/'.$id);
    }

    /**
     * Refused by its ID, whatever the status — `ObjectNotFound`, or
     * `Forbidden` for someone else's, each "4xx" by the documentation: a key
     * that lost its rights is told by the spend, read first.
     */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected || $exception->httpStatus === 403;
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function get(ConnectorSession $session, string $path, array $query = []): array
    {
        return $this->json($this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_key'))->get(self::BASE.$path, $query)));
    }

    /** No limit is documented: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
