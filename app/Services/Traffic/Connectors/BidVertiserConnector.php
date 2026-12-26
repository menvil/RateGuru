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
 * BidVertiser's API for advertisers, "beta version" 2.5
 * (https://api.swaggerhub.com/apis/BidVertiser/Advertisers/2.5-oas3): the key
 * in a header, everything under `BDV_API`, an error too, with HTTP 200. What
 * every campaign cost over the days asked for comes in one report, which
 * doesn't say its days: it is asked for one day at a time. The campaigns come
 * in one list.
 *
 * It gives "1 type of report per 1 hour per campaign", so a turn, more than
 * an hour after the last, reads one day. That is why the report by source is
 * left alone: it comes a hundred sources a page, each page a report of its
 * own, and leaves out the small ones; a click carries the price of its visit,
 * and the day is shared out by it.
 *
 * A campaign's blocked sources, sites here, are replaced whole, and it takes
 * one call about them an hour, the reading of them counted as one until it is
 * known not to be (`block_lists_every_minutes`): a list is read, and written
 * at the campaign's next turn. How the sources of a list are separated isn't
 * written of this one; by commas, as its others are: a list read otherwise is
 * not understood, and so never written over.
 *
 * An amount says its unit, "USD": any other is refused. Not documented: the
 * time zone of a day, taken for GMT, in which BidVertiser schedules
 * campaigns; and how a wrong key is refused. Unverified until checked on the
 * owner's key.
 */
final class BidVertiserConnector implements ReadsBlockLists, ReadsCampaigns, ReadsSpend, ReplacesBlockLists, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use ReadsCampaignBlockLists;

    private const string BASE = 'https://my.bidvertiser.com/bdv/bidvertiser/api/adv';

    /** What a campaign buys, by its `AD.TYPE`. */
    private const array FORMATS = ['DIRECT' => 'Direct', 'POP-UNDER' => 'Popunder', 'CONTEXTUAL-POP' => 'Contextual pop', 'PUSH' => 'Push', 'NATIVE' => 'Native'];

    /** Where its ad is made for, by its `AD.MEDIA`. */
    private const array DEVICES = ['MOBILE' => ['mobile'], 'DESKTOP' => ['desktop']];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        try {
            $answer = $this->ask($session, 'GET', '/BALANCE/');
        } catch (ConnectorException $exception) {
            // Whatever words it is refused in, asking for the balance takes nothing but the key.
            throw $exception->failure === TrafficConnectorFailure::Rejected ? new ConnectorException(TrafficConnectorFailure::Auth, $exception->httpStatus) : $exception;
        }

        $this->dollars($answer['RESULTS']['BALANCE'] ?? null);

        return new ConnectorAccount('BidVertiser account '.StrictAnswer::id($answer['ACCOUNT ID'] ?? null), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        $day = CarbonImmutable::parse($networkDay)->format('m/d/Y');
        // 0 is every campaign of the account.
        $results = $this->ask($session, 'POST', '/0/REPORTS/', ['START_DATE' => $day, 'END_DATE' => $day])['RESULTS'] ?? null;
        $rows = [];

        // The file spells it so here, and CAMPAIGNS everywhere else.
        foreach (StrictAnswer::rows($results['CAMPAGINS'] ?? $results['CAMPAIGNS'] ?? null) as $row) {
            $rows[] = [
                'campaign' => StrictAnswer::id($row['ID'] ?? null),
                'site' => '',
                'zone' => '',
                'amount' => $this->dollars($row['COST'] ?? null),
                'clicks' => StrictAnswer::count($row['VISITS'] ?? null),
                // REQUESTS are the visits it could have bought, not ads shown.
                'impressions' => null,
            ];
        }

        return new SpendDayReport(array_values(array_filter($rows, fn (array $row): bool => in_array($row['campaign'], $campaignIds, true))), true);
    }

    /** Everything but the countries, which the list doesn't name. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Countries]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach ($campaignIds === [] ? [] : StrictAnswer::rows($this->ask($session, 'GET', '/CAMPAIGNS/')['RESULTS']['CAMPAIGNS'] ?? null) as $campaign) {
            $id = StrictAnswer::id($campaign['ID'] ?? null);

            if (! in_array($id, $campaignIds, true)) {
                continue;
            }

            $bid = isset($campaign['BID']) ? TrafficMoney::stored($this->dollars($campaign['BID']), 6) : null;
            $budget = isset($campaign['DAILY BUDGET']) ? $this->dollars($campaign['DAILY BUDGET']) : null;

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['NAME']) ? (string) $campaign['NAME'] : null,
                devices: self::DEVICES[$campaign['AD']['MEDIA'] ?? ''] ?? null,
                format: self::FORMATS[$campaign['AD']['TYPE'] ?? ''] ?? null,
                // "Each visit will be charged according to your bid."
                bidModel: $bid === null ? null : 'click',
                bidMobile: $bid,
                bidDesktop: $bid,
                // 0 is no limit.
                dailyBudget: $budget === null ? null : TrafficMoney::stored($budget, 2),
            );
        }

        return $campaigns;
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site];
    }

    /** Its sources are codes of letters and figures: what couldn't stand in a list of them came with a click made up. */
    public function listable(ConnectorSession $session, TrafficBlockLevel $level, array $refs): array
    {
        return [array_values(array_filter($refs, self::isSource(...))), []];
    }

    public function replaceBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, array $refs): array
    {
        return [200, $this->blacklist($session, 'POST', $campaignId, ['SOURCES' => implode(',', $refs)])];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        return new CampaignBlockList($this->blacklist($session, 'GET', $campaignId));
    }

    /** Asked for a campaign's list by its number alone, with a key it takes, what it refuses is the number. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected;
    }

    /**
     * The sources a campaign blocks, by the answer to a read or to a write.
     * The file has them in a string for the one and in a list for the other,
     * the campaign and its list each alone or in a list.
     *
     * @param  array<string, string>  $body
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function blacklist(ConnectorSession $session, string $method, string $campaignId, array $body = []): array
    {
        if ($this->numbers([$campaignId]) === []) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $each = fn (mixed $found): array => StrictAnswer::rows(is_array($found) && ! array_is_list($found) ? [$found] : $found);
        $sources = [];

        foreach ($each($this->ask($session, $method, "/{$campaignId}/TARGETING/BLACKLIST/", $body)['RESULTS']['CAMPAIGNS'] ?? null) as $campaign) {
            if (StrictAnswer::id($this->accepted($campaign, 200)['ID'] ?? null) !== $campaignId) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            foreach ($each($campaign['BLACKLIST'] ?? null) as $list) {
                $named = $this->accepted($list, 200)['SOURCES'] ?? null;
                $named = is_string($named) ? array_filter(array_map(trim(...), explode(',', $named)), fn (string $source): bool => $source !== '') : $named;

                foreach (is_array($named) ? $named : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse) as $source) {
                    $sources[] = self::isSource($source = StrictAnswer::id($source)) ? $source : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
                }
            }

            return $sources;
        }

        throw new ConnectorException(TrafficConnectorFailure::Rejected);
    }

    private static function isSource(string $source): bool
    {
        return preg_match('/\A[^\s,;|]{1,120}\z/u', $source) === 1;
    }

    /**
     * An amount, `{"AMOUNT": 1.25, "UNITS": "USD"}`, in dollars or refused.
     *
     * @throws ConnectorException
     */
    private function dollars(mixed $amount): string
    {
        $value = StrictAnswer::amount(is_array($amount) ? $amount['AMOUNT'] ?? null : null);

        return StrictAnswer::id($amount['UNITS'] ?? null) === 'USD' ? $value : throw new ConnectorException(TrafficConnectorFailure::Currency);
    }

    /**
     * What an answer holds under `BDV_API`, or why it holds nothing:
     * `{"BDV_API":{"ERROR":{"ACTION":"BALANCE","NOTE":"Missing Headers","ADVICE":"","ID":1}}}`
     * is how a call without a key is answered, with HTTP 200.
     *
     * @param  array<string, string>  $body
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function ask(ConnectorSession $session, string $method, string $path, array $body = []): array
    {
        $response = $this->call(fn (PendingRequest $client): Response => $client
            ->withHeaders(['api_key' => (string) $session->get('api_key')])
            ->send($method, self::BASE.$path, $body === [] ? [] : ['json' => $body]));
        $answer = $this->json($response)['BDV_API'] ?? null;

        return $this->accepted(is_array($answer) ? $answer : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse, $response->status()), $response->status());
    }

    /**
     * An answer, or a part of one, that says no error.
     *
     * @param  array<mixed>  $answer
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function accepted(array $answer, int $status): array
    {
        return empty($answer['ERROR']) ? $answer : throw new ConnectorException(self::reason($status, is_array($answer['ERROR']) ? $answer['ERROR']['NOTE'] ?? null : null), $status);
    }

    /** By the file, any refusal is a 403, its words straight under `BDV_API`. */
    private function failureOf(Response $response): TrafficConnectorFailure
    {
        return self::reason($response->status(), $response->json('BDV_API.ERROR.NOTE') ?? $response->json('BDV_API.NOTE'));
    }

    /** Told by its words, the limits before the key: they are "per TOKEN". */
    private static function reason(int $status, mixed $said): TrafficConnectorFailure
    {
        $said = is_string($said) ? $said : '';

        return match (true) {
            $status === 429, preg_match('/limit|exceed|too many|per (hour|second)/i', $said) === 1 => TrafficConnectorFailure::RateLimited,
            in_array($status, [401, 403], true), preg_match('/key|token|header|authenticat|authori[sz]|credential/i', $said) === 1 => TrafficConnectorFailure::Auth,
            $status >= 500 => TrafficConnectorFailure::Unavailable,
            default => TrafficConnectorFailure::Rejected,
        };
    }

    /** "Limited to 1 call per 1 second", and half of one to spare. */
    private function pauseBetweenCalls(): int
    {
        return 1_500;
    }
}
