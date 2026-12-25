<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * MyBid's API (https://api.mybid.io/gateway/api-doc): a key that lives as
 * long as was chosen when it was made, everything in `{code, message, data}`,
 * the `code` saying how it went whatever the HTTP status. A day's spend is
 * one report by country, source and campaign, the only one to name two of
 * them together.
 *
 * What it calls a source is a site here. Sources are added to a campaign's
 * black list and taken off it by a call that sends nothing else of the
 * campaign. A black list sent clears a white list, so a campaign with one is
 * left alone. An entry of the list with a dash, one spot of a source or a
 * range, is no source: it isn't shown, and stays where it is.
 *
 * The balance is in dollars, whatever it is paid in (its help on payments).
 * Not documented: the time zone of a day, taken for UTC, by which its hourly
 * budgets and schedules go; what a day without spend is answered with, a
 * report without rows or the code of nothing found being taken for one; and
 * how many calls it takes. Unverified until checked on the owner's key.
 */
final class MyBidConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://api.mybid.io/gateway/v1/api';

    /** The `code` of an answer that found nothing: a campaign it doesn't have. */
    private const int NOTHING = 204;

    private const array FORMATS = ['popunder' => 'Popunder', 'inpage' => 'In-page push', 'push' => 'Push', 'native' => 'Native', 'banner' => 'Banner', 'video' => 'Video'];

    /** The formats sold by the click alone, an opened popunder being one; the others may be bought by the thousand, which a campaign doesn't say. */
    private const array SOLD_BY_CLICK = ['popunder', 'inpage', 'push'];

    /** @var list<string>|null the account's campaigns, read once a turn */
    private ?array $known = null;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        StrictAnswer::amount($this->get($session, '/current-balance')['current_balance'] ?? null);

        return new ConnectorAccount('MyBid account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $campaigns = $this->known($session, $campaignIds);

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $report = $this->data($this->ask($session, fn (PendingRequest $client): Response => $client->post(self::BASE.'/statistic', [
            'campaigns' => array_map(intval(...), $campaigns),
            'date_from' => $networkDay,
            'date_to' => $networkDay,
            'group_by' => 'country_source_campaign',
        ])));

        if ($report === null) {
            return new SpendDayReport([], true);
        }

        $rows = [];
        $short = TrafficMoney::of(StrictAnswer::amount($report['summary']['spent'] ?? null));

        foreach (StrictAnswer::rows($report['stats'] ?? null) as $row) {
            $place = ['campaign' => StrictAnswer::id($row['campaign_id'] ?? null), 'site' => StrictAnswer::id($row['source_id'] ?? null), 'zone' => ''];
            $cost = TrafficMoney::of(StrictAnswer::amount($row['spent'] ?? null));
            $same = $rows[implode('|', $place)] ?? ['amount' => '0', 'clicks' => 0, 'impressions' => 0];
            $short = $short->minus($cost);

            // The same source in another country.
            $rows[implode('|', $place)] = [
                ...$place,
                'amount' => TrafficMoney::stored(TrafficMoney::of($same['amount'])->plus($cost)),
                'clicks' => $same['clicks'] + StrictAnswer::count($row['clicks'] ?? null),
                'impressions' => $same['impressions'] + StrictAnswer::count($row['impressions'] ?? null),
            ];
        }

        // Whole once its rows add up to what the report says they do: a long one may come cut short.
        return new SpendDayReport(array_values($rows), $short->abs()->isLessThan('0.01'));
    }

    /** Everything but the devices: a campaign is narrowed to them by their operating systems. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach ($this->known($session, $campaignIds) as $id) {
            $campaign = $this->campaign($session, $id);
            $type = $campaign['adtype'] ?? null;
            $bid = in_array($type, self::SOLD_BY_CLICK, true) && isset($campaign['bid']) ? TrafficMoney::stored(StrictAnswer::amount($campaign['bid']), 6) : null;
            $budget = StrictAnswer::amount($campaign['daily_budget'] ?? 0);

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: $this->countries($campaign),
                format: is_string($type) ? self::FORMATS[$type] ?? null : null,
                bidModel: $bid === null ? null : 'click',
                bidMobile: $bid,
                bidDesktop: $bid,
                // 0 is no limit.
                dailyBudget: TrafficMoney::stored($budget, 2),
            );
        }

        return $campaigns;
    }

    /**
     * Where a campaign is shown, every country where it names none; nothing
     * for one shown everywhere but in some, which isn't a list of countries
     * it is shown in.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>|null
     */
    private function countries(array $campaign): ?array
    {
        if (! is_array($campaign['countries'] ?? null)) {
            return null;
        }

        $codes = fn (mixed $countries): array => is_array($countries) ? array_map(fn (mixed $code): string => strtoupper(StrictAnswer::id($code)), $countries) : [];
        $shown = $codes($campaign['countries']);
        $not = $codes($campaign['countries_black'] ?? null);

        return $shown === [] && $not !== [] ? null : array_values(array_diff($shown, $not));
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        $campaign = $this->campaign($session, $campaignId);
        $allowed = $this->listed($campaign, 'white_list');
        $blocked = $this->listed($campaign, 'black_list');

        if ($allowed !== []) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return new CampaignBlockList(array_values(array_filter($blocked, 'ctype_digit')));
    }

    /**
     * By the call that says what to do with the entries sent, `append` or
     * `remove`: the campaign's own takes the whole list, and would undo what
     * was changed in the panel meanwhile. What it answers with is a sentence,
     * so the change is judged by the list read back.
     */
    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // A source is a number: anything else came with a click made up, and would get the rest refused with it.
        $changes = array_filter(['remove' => $remove, 'append' => array_values(array_filter($add, 'ctype_digit'))]);

        return [$this->eachInTurn(array_map(fn (string $mode): callable => function () use ($session, $campaignId, $changes, $mode): Response {
            $response = $this->ask($session, fn (PendingRequest $client): Response => $client->put(self::BASE.'/campaigns/multiupdate', [
                'campaigns_ids' => [(int) $campaignId],
                'attributes' => ['black_list' => $changes[$mode], 'list_update_mode' => $mode],
            ]));
            $this->refuseByCode($this->json($response)['code'] ?? 200);

            return $response;
        }, array_keys($changes))), null];
    }

    /**
     * A campaign's list of sources, each a number or with a dash in it.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function listed(array $campaign, string $which): array
    {
        $entries = $campaign[$which] ?? null;

        if (! is_array($entries) || preg_grep('/\A\d+(-\d+)?\z/', $entries = array_values(array_map(StrictAnswer::id(...), $entries))) !== $entries) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return $entries;
    }

    /**
     * Those of the campaigns the account has: how a report asked for one it
     * doesn't — deleted there, a typo, a forged click — is answered isn't
     * documented.
     *
     * @param  list<string>  $campaignIds
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function known(ConnectorSession $session, array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $this->known ??= array_map(fn (array $campaign): string => StrictAnswer::id($campaign['id'] ?? null), StrictAnswer::rows($this->get($session, '/campaigns')));

        return array_values(array_intersect($campaignIds, $this->known));
    }

    /**
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function campaign(ConnectorSession $session, string $id): array
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($id)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $campaign = $this->get($session, '/campaign/'.$id);

        return StrictAnswer::id($campaign['id'] ?? null) === $id ? $campaign : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /** Asked for by its ID alone, so a refusal that isn't of the key is of the campaign; a key that lost its rights is told by the spend, read first. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected || $exception->httpStatus === 403;
    }

    /**
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function get(ConnectorSession $session, string $path): array
    {
        return $this->data($this->ask($session, fn (PendingRequest $client): Response => $client->get(self::BASE.$path)))
            ?? throw new ConnectorException(TrafficConnectorFailure::Rejected, self::NOTHING);
    }

    /**
     * What an answer holds; null where it says there is nothing.
     *
     * @return array<mixed>|null
     *
     * @throws ConnectorException
     */
    private function data(Response $response): ?array
    {
        $answer = $this->json($response);
        $code = $answer['code'] ?? null;

        if ($code === self::NOTHING && ($answer['data'] ?? null) === null) {
            return null;
        }

        $this->refuseByCode($code);

        return is_array($answer['data'] ?? null) ? $answer['data'] : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse, $response->status());
    }

    /** @throws ConnectorException */
    private function refuseByCode(mixed $code): void
    {
        if ($code !== 200) {
            throw new ConnectorException(match (true) {
                ! is_int($code) => TrafficConnectorFailure::UnexpectedResponse,
                in_array($code, [401, 403], true) => TrafficConnectorFailure::Auth,
                $code === 429 => TrafficConnectorFailure::RateLimited,
                $code >= 500 => TrafficConnectorFailure::Unavailable,
                default => TrafficConnectorFailure::Rejected,
            }, is_int($code) ? $code : null);
        }
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws ConnectorException
     */
    private function ask(ConnectorSession $session, callable $call): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $call($client->withHeaders(['X-Auth-Token' => (string) $session->get('api_key')])));
    }

    /** No limit is documented: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
