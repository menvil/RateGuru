<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Adexium's Developer API (https://docs.adexium.io/advertiser/developer-api,
 * its file https://api.adexium.io/api/doc.json): a key the account manager
 * has to allow first, sent as a bearer token. Statistics take one split a
 * call: a day is asked for campaign by campaign, by source. A campaign is
 * read by its ID, its sources to block are put on its list several at a time
 * and taken off by their row.
 *
 * A source's code names its site by the first six characters and, being
 * longer, one placement of it. The link's [SOURCE_ID] always names the
 * placement, so a longer code is a site here; what a six-character one cost
 * is the campaign's, no click naming it. The file has the statistics by
 * source give both, and the guide for AI agents shows a short one: should
 * they turn out short alone, spend is still right by campaign, and `placement`
 * is the split to try.
 *
 * Not documented: the time zone of a day, taken for UTC, in which Adexium
 * counts a publisher's days, a campaign's hours and its last day. Unverified
 * until checked on a real key.
 */
final class AdexiumConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://api.adexium.io/api/v1';

    /** A source's code, six letters and digits of the site and what is after them: "EQL839159017", or a direct link's placement, which its owner names. */
    private const string SOURCE = '/\A(?=\d{0,5}[A-Z])[A-Z0-9]{6}(\S*)\z/i';

    /** What Adexium calls a value it couldn't tell. */
    private const string UNKNOWN = 'N/A';

    /** Sources a call blocks at most (DeveloperApiSourcesAddRequest). */
    private const int SOURCES_A_CALL = 500;

    /** What a campaign shows by its channel, and what its bid is for (docs, formats and pricing). */
    private const array CHANNELS = [
        'web_pops' => ['Popunder', 'cpm'],
        'web_inpage' => ['In-page push', 'click'],
        'web_push' => ['Push', 'click'],
        'tma' => ['Telegram Mini Apps', 'cpm'],
        'bot' => ['Telegram bot', 'cpm'],
        'ime_messenger' => ['iMe Messenger', 'cpm'],
    ];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        try {
            $balance = $this->json($this->get($session, '/account/balance'));
            // A key may be allowed to read the balance and nothing of the campaigns.
            StrictAnswer::rows($this->json($this->get($session, '/campaigns', ['perPage' => '1']))['data'] ?? null);
        } catch (ConnectorException $exception) {
            // Neither call asks for anything but what the key opens, so a refusal is of the key, whatever it says.
            throw $exception->failure === TrafficConnectorFailure::Rejected ? new ConnectorException(TrafficConnectorFailure::Auth, $exception->httpStatus) : $exception;
        }

        if (strtoupper(StrictAnswer::id($balance['currency'] ?? null)) !== 'USD') {
            throw new ConnectorException(TrafficConnectorFailure::Currency);
        }

        // The API doesn't say whose account the key opens.
        return new ConnectorAccount('Adexium account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $rows = [];

        foreach ($campaignIds as $id) {
            try {
                $sources = $this->statistics($session, $id, $networkDay);
            } catch (ConnectorException $exception) {
                // One the network doesn't know, or another account's, cost this one nothing.
                if ($this->unknownCampaign($exception)) {
                    continue;
                }

                throw $exception;
            }

            foreach ($sources as $site => $row) {
                $rows[] = ['campaign' => $id, 'site' => (string) $site, 'zone' => '', ...$row];
            }
        }

        // Every source a campaign was shown on is in its one answer.
        return new SpendDayReport($rows, true);
    }

    /** Everything but the devices, which the API doesn't say. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $campaigns = [];

        foreach ($campaignIds as $id) {
            // A campaign the network doesn't know — deleted there, a typo, a forged click — is left out.
            try {
                $campaign = $this->json($this->ofCampaign($session, 'GET', $id, '/campaigns/'.$id));
            } catch (ConnectorException $exception) {
                if ($this->unknownCampaign($exception)) {
                    continue;
                }

                throw $exception;
            }

            if (StrictAnswer::id($campaign['id'] ?? null) !== $id) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            [$format, $bidModel] = self::CHANNELS[$campaign['channel'] ?? ''] ?? [null, null];
            // On Auto CPA the network chooses the bid, and `price` isn't it.
            $bid = $bidModel === null || isset($campaign['targetCpa']) ? null : TrafficMoney::stored(StrictAnswer::amount($campaign['price'] ?? null), 6);
            $budget = StrictAnswer::amount($campaign['budgetLimit'] ?? 0);

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: self::countriesOf($campaign),
                format: $format,
                bidModel: $bid === null ? null : $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                // The limit for good is `totalBudget`.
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
        $list = $this->json($this->ofCampaign($session, 'GET', $campaignId, '/campaigns/'.$campaignId.'/sources'));
        $rows = [];

        foreach (StrictAnswer::rows($list['sources'] ?? null) as $row) {
            $rows[StrictAnswer::id($row['source'] ?? null)] = StrictAnswer::id($row['id'] ?? null);
        }

        // An empty list allows everything whichever it is, and takes a source to block.
        if ($rows !== [] && ($list['mode'] ?? null) === 'allow') {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        if (! in_array($list['mode'] ?? null, ['block', 'allow'], true)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return new CampaignBlockList(array_map(strval(...), array_keys($rows)), $rows);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        $sources = '/campaigns/'.$campaignId.'/sources';
        $status = $this->eachInTurn(array_map(fn (string $source): callable => fn (): Response => $this->ofCampaign($session, 'DELETE', $campaignId, $sources.'/'.$list->from[$source]), $remove));
        // One code the network doesn't know gets the whole call refused; one written as none of its own isn't sent.
        $known = array_values(preg_grep(self::SOURCE, $add) ?: []);

        return [$this->byHalvesWhereRefused($known, fn (array $some): Response => $this->ofCampaign($session, 'POST', $campaignId, $sources, ['mode' => 'block', 'sources' => $some]), self::SOURCES_A_CALL) ?? $status, null];
    }

    /**
     * What a campaign cost on a day by source, whole sources and one the
     * network couldn't tell together under no name.
     *
     * @return array<array-key, array{amount: string, clicks: int, impressions: int}>
     *
     * @throws ConnectorException
     */
    private function statistics(ConnectorSession $session, string $campaignId, string $networkDay): array
    {
        $sources = [];

        foreach (StrictAnswer::rows($this->json($this->ofCampaign($session, 'GET', $campaignId, '/campaigns/stats/'.$campaignId, ['startDate' => $networkDay, 'endDate' => $networkDay, 'splitBy' => 'source']))) as $row) {
            $code = StrictAnswer::id($row['id'] ?? null);

            $site = match (true) {
                $code === self::UNKNOWN => '',
                preg_match(self::SOURCE, $code, $named) === 1 => $named[1] === '' ? '' : $code,
                default => throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse),
            };
            $same = $sources[$site] ?? ['amount' => '0', 'clicks' => 0, 'impressions' => 0];
            $sources[$site] = [
                'amount' => TrafficMoney::stored(TrafficMoney::of($same['amount'])->plus(TrafficMoney::of(StrictAnswer::amount($row['spend'] ?? null)))),
                'clicks' => $same['clicks'] + StrictAnswer::count($row['clicks'] ?? null),
                'impressions' => $same['impressions'] + StrictAnswer::count($row['impressions'] ?? null),
            ];
        }

        return $sources;
    }

    /**
     * Where a campaign is shown, every country where it names none; nothing
     * for one shown everywhere but in those it names.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>|null
     */
    private static function countriesOf(array $campaign): ?array
    {
        $listed = $campaign['countries'] ?? null;

        if (! is_array($listed) || ($listed !== [] && ($campaign['countryIncluded'] ?? null) !== true)) {
            return null;
        }

        $countries = array_values(array_map(fn (mixed $code): string => is_string($code) ? strtoupper($code) : '', $listed));

        return preg_grep('/\A[A-Z]{2}\z/', $countries) === $countries ? $countries : null;
    }

    /** One it doesn't have, or another account's; a key refused, or not allowed the call, is told apart by its words. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected && in_array($exception->httpStatus, [403, 404], true);
    }

    /** A key it refuses comes with a 400 — "Unable to authorize" — and one without the right to a call with a 403 naming the scope it lacks (docs, API keys). */
    private function failureOf(Response $response): TrafficConnectorFailure
    {
        $said = $response->body();

        return match (true) {
            $response->status() === 401,
            stripos($said, 'unable to authorize') !== false,
            $response->status() === 403 && stripos($said, 'scope') !== false => TrafficConnectorFailure::Auth,
            // A Telegram bot campaign has no list of sources.
            str_contains($said, 'source_list_not_supported') => TrafficConnectorFailure::Unsupported,
            $response->status() === 429 => TrafficConnectorFailure::RateLimited,
            $response->serverError() => TrafficConnectorFailure::Unavailable,
            default => TrafficConnectorFailure::Rejected,
        };
    }

    /** It answers "about 2 requests per second" (docs, AI agent). */
    private function pauseBetweenCalls(): int
    {
        return 600;
    }

    /**
     * A call about one campaign.
     *
     * @param  array<string, mixed>  $sent
     *
     * @throws ConnectorException
     */
    private function ofCampaign(ConnectorSession $session, string $method, string $campaignId, string $path, array $sent = []): Response
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        return $this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_key'))->send($method, self::BASE.$path, $sent === [] ? [] : [$method === 'GET' ? 'query' : 'json' => $sent]));
    }

    /**
     * @param  array<string, string>  $query
     *
     * @throws ConnectorException
     */
    private function get(ConnectorSession $session, string $path, array $query = []): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client->withToken((string) $session->get('api_key'))->get(self::BASE.$path, $query));
    }
}
