<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * PopCash's API (https://docs-api.popcash.net/): the key in a header, spend
 * from `reports/advertiser` in GMT, one breakdown a call — the day by
 * campaign, then each campaign that cost something by website. Not
 * documented, and read the likeliest way: where a row says its campaign
 * (`campaign`) and its website (`website`), the file showing rows by day
 * alone, and that one day is a start and an end the same. A row without
 * their numbers there fails the read.
 *
 * Sites are blocked through the campaign's list of excluded websites: added
 * to it with `append`, and written whole to take one off, as no call takes
 * off one. The account's blacklist for all campaigns at once is neither read
 * nor written.
 *
 * PopCash counts in dollars alone — its bids, budgets and deposits are priced
 * in them — and its API names no currency, so none is checked. Unverified
 * until checked on the owner's key.
 */
final class PopCashConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    public const string BASE = 'https://api.popcash.net';

    /** What a report is broken down by (`reportType`). */
    private const int BY_WEBSITE = 2;

    private const int BY_CAMPAIGN = 3;

    /** What a campaign's list of websites is for (`type`, written as `siteTargeting`). */
    private const int EXCLUDED = 1;

    private const int INCLUDED = 2;

    private const int HIGHEST_ID = 2_147_483_647;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $account = $this->json($this->ask($session, fn (PendingRequest $client): Response => $client->get(self::BASE.'/me')));

        return new ConnectorAccount(StrictAnswer::id($account['username'] ?? null), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        $costs = [];

        foreach ($this->report($session, '/reports/advertiser', $networkDay, self::BY_CAMPAIGN) as $row) {
            $costs[$this->numberOf($row, 'campaign')] = StrictAnswer::amount($row['ssp'] ?? null);
        }

        return SpendDayReport::campaignByCampaign($campaignIds, $costs, fn (string $id): array => array_map(fn (array $row): array => [
            'site' => $this->numberOf($row, 'website'),
            'zone' => '',
            'amount' => StrictAnswer::amount($row['ssp'] ?? null),
            'clicks' => null,
            'impressions' => StrictAnswer::count($row['svis'] ?? null),
        ], $this->report($session, '/reports/advertiser/campaign/'.$id, $networkDay, self::BY_WEBSITE)));
    }

    /**
     * A day's report. One PopCash has queued isn't made yet — its file
     * doesn't say what to ask for then — and is tried again at the next turn,
     * never taken for a day with nothing in it.
     *
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function report(ConnectorSession $session, string $path, string $networkDay, int $breakdown): array
    {
        $day = CarbonImmutable::parse($networkDay)->format('m/d/Y');
        $answer = $this->json($this->ask($session, fn (PendingRequest $client): Response => $client->post(self::BASE.$path, ['startDate' => $day, 'endDate' => $day, 'reportType' => $breakdown])));

        return match ($answer['isQueued'] ?? null) {
            false => StrictAnswer::rows($answer['report'] ?? null),
            true => throw new ConnectorException(TrafficConnectorFailure::Timeout),
            default => throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse),
        };
    }

    /**
     * What a row is broken down by, by its number: a name or a domain in its
     * place would match no click.
     *
     * @param  array<mixed>  $row
     *
     * @throws ConnectorException
     */
    private function numberOf(array $row, string $what): string
    {
        $id = StrictAnswer::id($row[$what] ?? null);

        return ctype_digit($id) ? $id : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /** Everything but the devices: they come by names the API's file doesn't list, and a campaign for phones may be one by its operating systems alone. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach ($campaignIds as $id) {
            // A campaign PopCash doesn't know — deleted there, a typo, a forged click — is left out.
            try {
                $campaign = $this->ofCampaign($session, $id);
                // Told with the hours the campaign runs in; a campaign needs none, and nought is one without it.
                $dailyBudget = StrictAnswer::amount($this->ofCampaign($session, $id, '/parting')['dailyBudget'] ?? 0);
            } catch (ConnectorException $exception) {
                if ($this->unknownCampaign($exception)) {
                    continue;
                }

                throw $exception;
            }

            if (StrictAnswer::id($campaign['id'] ?? null) !== $id) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            // The price of one visitor, a popunder shown being one.
            $bid = isset($campaign['bid']) ? TrafficMoney::stored(StrictAnswer::amount($campaign['bid']), 6) : null;

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: isset($campaign['countries']) ? array_map(fn (array $country): string => strtoupper(StrictAnswer::id($country['code'] ?? null)), StrictAnswer::rows($campaign['countries'])) : null,
                // PopCash sells nothing else.
                format: 'Popunder',
                bidModel: $bid === null ? null : 'click',
                bidMobile: $bid,
                bidDesktop: $bid,
                dailyBudget: (float) $dailyBudget > 0 ? TrafficMoney::stored($dailyBudget, 2) : null,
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
        $targeting = $this->ofCampaign($session, $campaignId, '/targeting');
        $type = is_numeric($targeting['type'] ?? null) ? (int) $targeting['type'] : null;
        $websites = $targeting['website'] ?? null;

        if ($type === self::INCLUDED) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        // Which of the two a campaign with no list says it is isn't documented: with no website on it, it excludes none either way.
        if (! is_array($websites) || ($type !== self::EXCLUDED && $websites !== [])) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return new CampaignBlockList(array_values(array_map(StrictAnswer::id(...), $websites)));
    }

    /** Judged by the list read back: an `append` left out replacing the list is how its file reads, not what it says. */
    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // A website named by no number of PopCash's is not sent, and is not on the list read.
        $add = array_values(array_filter($add, $this->isId(...)));

        if ($add === [] && $remove === []) {
            return [null, $list->refs];
        }

        return [$this->ask($session, fn (PendingRequest $client): Response => $client->post(self::BASE.'/campaigns/'.$campaignId.'/targeting', [
            'append' => $remove === [],
            'siteTargeting' => self::EXCLUDED,
            'websitesIds' => array_map(intval(...), $remove === [] ? $add : $this->rewritten($list, $add, $remove)),
        ]))->status(), null];
    }

    /**
     * What PopCash says of a campaign: the campaign itself, or a part of it.
     *
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function ofCampaign(ConnectorSession $session, string $id, string $part = ''): array
    {
        if (! $this->isId($id)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected);
        }

        return $this->json($this->ask($session, fn (PendingRequest $client): Response => $client->get(self::BASE.'/campaigns/'.$id.$part)));
    }

    /** Whether PopCash may have given it: its IDs are 32-bit numbers, and one that isn't came with a click made up. */
    private function isId(string $ref): bool
    {
        return (string) (int) $ref === $ref && (int) $ref > 0 && (int) $ref <= self::HIGHEST_ID;
    }

    /**
     * Asked for by nothing but its number, so a refusal that isn't of the key
     * is of the campaign. A 403 is the key's by PopCash's file, but may as well
     * be another account's campaign, named by a forged click: a key that lost
     * its rights is told by the spend, read first.
     */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected || $exception->httpStatus === 403;
    }

    /** A key it refuses is told in words — `errors.message`: "Missing access token!" — with a 400, or a 404 by its file, as anything else it refuses may be. */
    private function failureOf(Response $response): TrafficConnectorFailure
    {
        $said = $response->json('errors.message');

        return match (true) {
            in_array($response->status(), [401, 403], true) => TrafficConnectorFailure::Auth,
            is_string($said) && preg_match('/token|api.?key/i', $said) === 1 => TrafficConnectorFailure::Auth,
            $response->status() === 429 => TrafficConnectorFailure::RateLimited,
            $response->serverError() => TrafficConnectorFailure::Unavailable,
            default => TrafficConnectorFailure::Rejected,
        };
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws ConnectorException
     */
    private function ask(ConnectorSession $session, callable $call): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $call($client->withHeaders(['X-Api-Key' => (string) $session->get('api_key')])));
    }
}
