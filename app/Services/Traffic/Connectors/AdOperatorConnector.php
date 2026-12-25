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
 * AdOperator's API (https://api.adoperator.com/docs, its file 1.1): a bearer
 * token, one good at a time. A day's spend is one report by campaign and
 * subid, in UTC and in dollars. A subid, the one place the network names, is
 * a site here.
 *
 * A campaign has one list of subids, of those it blocks or of those it
 * allows. Adding to the one takes from the other, so which it has is read
 * first, and a campaign that allows is left alone. Its budget and the rest
 * come from the campaign itself.
 *
 * Which methods an account may call depends on it — "limited or restricted
 * API access" until it has spent $3,000, the help says, without naming them.
 * One closed to it costs only what it was for (outsideTheReport()). Not
 * documented, and taken for likely: that a row of the report names its
 * campaign by its ID, and how often the API may be called.
 *
 * Unverified until checked on a real token.
 */
final class AdOperatorConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://api.adoperator.com';

    /** The most rows a page of the report may have. */
    private const int PAGE = 1000;

    /** Pages a day may take before the answer is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** What a campaign shows, by its `type`. */
    private const array FORMATS = [1 => 'Popunder', 2 => 'Push', 3 => 'In-page push'];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        StrictAnswer::amount($this->json($this->get($session, '/v1/advertisers/balance'))['data'] ?? null);
        // A token that opens the balance and not the report would read nothing.
        $this->report($session, CarbonImmutable::now(ConnectorDescription::of(TrafficConnector::AdOperator)->reportsIn)->toDateString(), 1);

        // The API doesn't say whose account the token opens.
        return new ConnectorAccount('AdOperator account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        // An ID that is no number names no campaign of the network (campaignBlockList()).
        $campaigns = array_values(array_filter($campaignIds, 'ctype_digit'));

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $rows = [];

        for ($page = 1; ; $page++) {
            $answer = $this->report($session, $networkDay, $page);
            $found = StrictAnswer::rows($answer['items'] ?? null);
            $rows = [...$rows, ...array_map(fn (array $row): array => $this->spendRow($row, $networkDay), $found)];

            if (count($rows) >= StrictAnswer::count(is_array($answer['meta'] ?? null) ? $answer['meta']['totalItems'] ?? null : null)) {
                break;
            }

            // Fewer rows than it says there are, and no more to come: a page is missing.
            if ($found === [] || $page === self::MOST_PAGES) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }
        }

        $total = is_array($answer['total'] ?? null) ? $answer['total']['cost'] ?? null : null;
        $sum = array_sum(array_map(fn (array $row): float => (float) $row['amount'], $rows));

        return new SpendDayReport(
            array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaigns, true))),
            $rows === [] || abs((float) StrictAnswer::amount($total) - $sum) <= 0.01,
        );
    }

    /** Everything but the devices: a campaign targets operating systems, not them. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach (array_filter($campaignIds, 'ctype_digit') as $id) {
            // A campaign the network doesn't know — deleted there, a typo, a forged click — is left out.
            try {
                $campaign = $this->json($this->outsideTheReport(fn (): Response => $this->get($session, '/v1/advertisers/campaigns/'.$id)))['data'] ?? null;
            } catch (ConnectorException $exception) {
                if ($this->unknownCampaign($exception)) {
                    continue;
                }

                throw $exception;
            }

            if (! is_array($campaign) || StrictAnswer::id($campaign['id'] ?? null) !== $id) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            // The price of a popunder's one view, which is a visit, and of a click on anything else.
            $bid = isset($campaign['bid']) ? TrafficMoney::stored(StrictAnswer::amount($campaign['bid']), 6) : null;
            $budget = StrictAnswer::amount($campaign['budget_daily'] ?? 0);

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: self::countries($campaign),
                format: self::FORMATS[$campaign['type'] ?? 0] ?? null,
                bidModel: $bid === null ? null : 'click',
                bidMobile: $bid,
                bidDesktop: $bid,
                // 0 is no limit.
                dailyBudget: TrafficMoney::stored($budget, 2),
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
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        // The other list of a campaign reads as empty, as one it doesn't have.
        if ($this->subids($session, $campaignId, 'include') !== []) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return new CampaignBlockList($this->subids($session, $campaignId, 'exclude'));
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // A subid may be any string, but none has a space in it: one that has came with a click made up, and would get the rest refused with it.
        $add = array_values(preg_grep('/\A[^\s\p{C}]{1,255}\z/u', $add) ?: []);

        if ($add === [] && $remove === []) {
            return [null, $list->refs];
        }

        // Added a few at a time; taken off only by sending the list whole.
        [$method, $subids] = $remove === [] ? ['PATCH', $add] : ['PUT', $this->rewritten($list, $add, $remove)];
        $response = $this->outsideTheReport(fn (): Response => $this->call(fn (PendingRequest $client): Response => $client
            ->withToken((string) $session->get('api_token'))
            ->send($method, self::BASE."/v1/advertisers/campaigns/{$campaignId}/targeting/subid/exclude", ['json' => ['subid' => $subids]])));

        return [$response->status(), null];
    }

    /**
     * A page of the day's report, of every campaign of the account: an ID made
     * up in a click never gets the day refused. In an order that holds from
     * page to page.
     *
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function report(ConnectorSession $session, string $networkDay, int $page): array
    {
        return $this->json($this->get($session, "/v2/advertisers/reports?groupBy[]=date&groupBy[]=campaign&groupBy[]=subid&dateFrom={$networkDay}&dateTo={$networkDay}"
            .'&sortBy[campaign]=asc&sortBy[subid]=asc&limit='.self::PAGE."&page={$page}"));
    }

    /**
     * @param  array<mixed>  $row
     * @return array{campaign: string, site: string, zone: string, amount: string, clicks: int, impressions: int}
     */
    private function spendRow(array $row, string $networkDay): array
    {
        $campaign = StrictAnswer::id($row['campaign'] ?? null);
        $subid = $row['subid'] ?? null;

        // A name where the ID is looked for would match no click. Traffic without a subid has an empty one.
        if (substr(StrictAnswer::id($row['date'] ?? null), 0, 10) !== $networkDay || ! ctype_digit($campaign) || ! (is_string($subid) || is_int($subid))) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return [
            'campaign' => $campaign,
            'site' => trim((string) $subid),
            'zone' => '',
            'amount' => StrictAnswer::amount($row['cost'] ?? null),
            'clicks' => StrictAnswer::count($row['clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['impressions'] ?? null),
        ];
    }

    /**
     * The subids a campaign allows or blocks.
     *
     * @param  'include'|'exclude'  $list
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function subids(ConnectorSession $session, string $campaignId, string $list): array
    {
        $subids = $this->json($this->outsideTheReport(fn (): Response => $this->get($session, "/v1/advertisers/campaigns/{$campaignId}/targeting/subid/{$list}")))['subid'] ?? null;

        return is_array($subids) ? array_values(array_map(StrictAnswer::id(...), $subids)) : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * Where a campaign is shown: the countries it lists, or every one where
     * it lists none and is narrowed by no region or city. Everywhere but in
     * the countries listed is nothing a list of countries can say.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>|null
     */
    private static function countries(array $campaign): ?array
    {
        $listed = $campaign['countries'] ?? null;

        return match (true) {
            ! is_array($listed) => null,
            $listed === [] => ($campaign['regions'] ?? []) === [] && ($campaign['cities'] ?? []) === [] ? [] : null,
            ($campaign['countries_mode'] ?? null) !== 'WHITELIST' || preg_grep('/\A[A-Z]{2}\z/', $listed) !== $listed => null,
            default => array_values($listed),
        };
    }

    /**
     * A call beside the report, which every turn has read by then: a token
     * refused here (HTTP 403) is one good for less than the rest, not one to
     * replace, and costs what the call was for alone.
     *
     * @param  callable(): Response  $call
     *
     * @throws ConnectorException
     */
    private function outsideTheReport(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectorException $exception) {
            throw $exception->httpStatus === 403 ? new ConnectorException(TrafficConnectorFailure::Rejected, 403) : $exception;
        }
    }

    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_token'))->get(self::BASE.$path));
    }

    /** The network writes no limit: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
