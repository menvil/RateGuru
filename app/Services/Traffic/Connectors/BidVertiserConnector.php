<?php

namespace App\Services\Traffic\Connectors;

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
 * an hour after the last, reads one day. That is why two things its API has
 * are left alone. The report by source comes a hundred sources a page, each
 * page a report of its own, and leaves out the small ones: a click carries
 * the price of its visit, and the day is shared out by it. The list of
 * blocked sources is only ever replaced whole, and a campaign takes one such
 * call an hour: the reading of it that has to come first is that call.
 *
 * An amount says its unit, "USD": any other is refused. Not documented: the
 * time zone of a day, taken for GMT, in which BidVertiser schedules
 * campaigns; and how a wrong key is refused. Unverified until checked on the
 * owner's key.
 */
final class BidVertiserConnector implements ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;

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

        return match (true) {
            ! is_array($answer) => throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse, $response->status()),
            isset($answer['ERROR']) => throw new ConnectorException($this->failureOf($response), $response->status()),
            default => $answer,
        };
    }

    /** Told by its words, the limits before the key: they are "per TOKEN". By the file, any refusal is a 403, its words straight under `BDV_API`. */
    private function failureOf(Response $response): TrafficConnectorFailure
    {
        $said = $response->json('BDV_API.ERROR.NOTE') ?? $response->json('BDV_API.NOTE');
        $said = is_string($said) ? $said : '';

        return match (true) {
            $response->status() === 429, preg_match('/limit|exceed|too many|per (hour|second)/i', $said) === 1 => TrafficConnectorFailure::RateLimited,
            in_array($response->status(), [401, 403], true), preg_match('/key|token|header|authenticat|authori[sz]|credential/i', $said) === 1 => TrafficConnectorFailure::Auth,
            $response->serverError() => TrafficConnectorFailure::Unavailable,
            default => TrafficConnectorFailure::Rejected,
        };
    }

    /** "Limited to 1 call per 1 second", and half of one to spare. */
    private function pauseBetweenCalls(): int
    {
        return 1_500;
    }
}
