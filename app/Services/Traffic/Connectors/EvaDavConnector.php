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
 * EvaDav's API (https://evadavapi.com/docs/api, version 2.2): a key its
 * manager gives, sent in a header, everything in `{success, data}` or
 * `{success, error}`. Statistics take one breakdown a call: a day by campaign,
 * then each campaign that cost something by source. A source is named with its
 * zone before it, "s123_abc": the zone is a site here, the source a zone.
 *
 * What a campaign blocks is kept in audiences, lists of sources of their own
 * that any campaign may name. All a campaign names are read; what RateGuru
 * blocks goes to one it makes for that campaign alone, found again by its
 * name, so a list the campaign shares is never added to. A source let go is
 * taken off whichever holds it. A campaign that names an audience to allow is
 * left alone. That a zone could be blocked by its own number isn't documented.
 *
 * The network counts in dollars (its terms, payments) and the API names no
 * currency, so none is checked. A popunder's bid is said to be `cpm` and
 * priced as a single view, so no bid is read. Not documented: the time zone of
 * a day, taken for UTC, how many calls it takes, and that `total` counts the
 * rows. Unverified until checked on a real key.
 */
final class EvaDavConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://evadavapi.com/api/v2.2';

    /** A source and its zone: "s755_248926-246349", or a zone's only one. */
    private const string SOURCE = '/\A([a-z]+\d+)(?:_\S+)?\z/i';

    /** Rows asked for at a time, the most it gives. */
    private const int PAGE = 1_000;

    /** Pages an answer may take before it is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** Sources sent in a call; the network says no most. */
    private const int SOURCES_A_CALL = 200;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $account = $this->data($this->send($session, 'GET', '/account/me'));

        return match ($account['authorized'] ?? null) {
            true => new ConnectorAccount('EvaDav account '.StrictAnswer::id($account['login'] ?? null), 'USD'),
            // A key it doesn't know is a guest's.
            false => throw new ConnectorException(TrafficConnectorFailure::Auth),
            default => throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse),
        };
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        $day = ['day' => CarbonImmutable::parse($networkDay)->format('d.m.Y')];
        $costs = [];

        // Every campaign of the account, not only those asked about: an ID made up in a click never gets the day refused.
        foreach (StrictAnswer::rows($this->everyOne($session, 'POST', '/advertiser/stats/campaign', 'stat', body: $day)) as $row) {
            $id = StrictAnswer::id($row['campaignId'] ?? null);

            if (! ctype_digit($id)) {
                throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            }

            $costs[$id] = StrictAnswer::amount($row['cost'] ?? null);
        }

        return SpendDayReport::campaignByCampaign($campaignIds, $costs, fn (string $id): array => array_map(
            $this->spendRow(...),
            StrictAnswer::rows($this->everyOne($session, 'POST', '/advertiser/stats/source', 'stat', body: [...$day, 'campaignId' => (int) $id])),
        ));
    }

    /** Neither the bid, whose unit isn't told, nor the devices, which come as numbers. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Bid, TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        // Without an ID of the network's — a number — the list would be of every campaign.
        $asked = array_values(array_filter($campaignIds, 'ctype_digit'));
        $campaigns = [];

        foreach ($asked === [] ? [] : StrictAnswer::rows($this->everyOne($session, 'POST', '/advertiser/campaigns/list', 'campaigns', ['extended' => 1], ['CampaignsFilter' => ['campaignIds' => array_map(intval(...), $asked)]])) as $campaign) {
            $id = StrictAnswer::id($campaign['id'] ?? null);

            if (! in_array($id, $asked, true)) {
                continue;
            }

            $settings = is_array($campaign['settings'] ?? null) ? $campaign['settings'] : [];
            $budget = $settings['budgetLimitDaily'] ?? null;

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: self::countriesOf($settings),
                format: match ($campaign['format'] ?? null) {
                    'push' => ($settings['pushTypes'] ?? null) === ['in_page'] ? 'In-page push' : 'Push',
                    'popunder' => 'Popunder',
                    'native' => 'Native',
                    'banner' => 'Banner',
                    default => null,
                },
                // 0 is no limit.
                dailyBudget: $budget === null ? null : TrafficMoney::stored(StrictAnswer::amount($budget), 2),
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
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $named = $this->data($this->send($session, 'GET', '/advertiser/campaigns/get-audiences', ['id' => $campaignId]));

        if (! is_array($named['audiencesBL'] ?? null) || ! is_array($named['audiencesWL'] ?? null)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        if ($named['audiencesWL'] !== []) {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        $audiences = [];

        foreach ($named['audiencesBL'] as $audience) {
            $audience = StrictAnswer::id($audience);

            try {
                $audiences[$audience] = array_map(StrictAnswer::id(...), $this->everyOne($session, 'GET', '/advertiser/sources/list', 'sources', ['id' => $audience]));
            } catch (ConnectorException $exception) {
                // It is the audience that was refused, not the campaign: a list not read, never one it doesn't have.
                throw $this->unknownCampaign($exception) ? new ConnectorException(TrafficConnectorFailure::UnexpectedResponse) : $exception;
            }
        }

        return new CampaignBlockList(array_values(array_unique(array_merge([], ...array_values($audiences)))), $audiences);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        $status = null;
        $send = fn (string $change, string $audience): callable => function (array $sources) use ($session, $change, $audience): Response {
            $response = $this->send($session, 'POST', '/advertiser/sources/'.$change, [], ['audience' => (int) $audience, 'sources' => $sources]);
            $this->data($response);

            return $response;
        };

        foreach ($list->from as $audience => $sources) {
            $status = $this->byHalvesWhereRefused(array_values(array_intersect($remove, $sources)), $send('delete', (string) $audience), self::SOURCES_A_CALL) ?? $status;
        }

        // One written as none of the network's came with a click made up: it is not sent, and is not on the list read back.
        $add = array_values(preg_grep(self::SOURCE, $add) ?: []);

        if ($add === []) {
            return [$status, null];
        }

        $named = array_map(strval(...), array_keys($list->from));
        $own = $this->ownAudience($session, $campaignId, $named);
        $audience = $own ?? $this->newAudience($session, $campaignId);
        $status = $this->byHalvesWhereRefused($add, $send('add', $audience), self::SOURCES_A_CALL);

        // Named by the campaign once it holds what it is for: the audiences it named before, and this one.
        if ($own === null) {
            $response = $this->send($session, 'POST', '/advertiser/campaigns/update-audiences', ['id' => $campaignId], ['audiencesBL' => [...$named, $audience], 'audiencesWL' => []]);
            $this->data($response);
            $status = $response->status();
        }

        return [$status, null];
    }

    /**
     * The audience made for this campaign's blocks, where the campaign still
     * names it. One it no longer names was taken from it in the panel, and
     * would bring back what was blocked before: another is made then.
     *
     * @param  list<string>  $named  the audiences the campaign blocks by
     */
    private function ownAudience(ConnectorSession $session, string $campaignId, array $named): ?string
    {
        foreach ($named as $audience) {
            if (($this->data($this->send($session, 'GET', '/advertiser/audiences/get', ['id' => $audience]))['name'] ?? null) === self::audienceFor($campaignId)) {
                return $audience;
            }
        }

        return null;
    }

    private function newAudience(ConnectorSession $session, string $campaignId): string
    {
        return StrictAnswer::id($this->data($this->send($session, 'POST', '/advertiser/audiences/create', [], ['name' => self::audienceFor($campaignId), 'type' => 'targeting']))['id'] ?? null);
    }

    private static function audienceFor(string $campaignId): string
    {
        return site_name().': blocked in campaign '.$campaignId;
    }

    /**
     * @param  array<mixed>  $row
     * @return array{site: string, zone: string, amount: string, clicks: int, impressions: int}
     *
     * @throws ConnectorException
     */
    private function spendRow(array $row): array
    {
        $source = StrictAnswer::id($row['source'] ?? null);

        // A site no click names would leave the figure without its visits.
        if (preg_match(self::SOURCE, $source, $named) !== 1) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return [
            'site' => $named[1],
            'zone' => $source,
            'amount' => StrictAnswer::amount($row['cost'] ?? null),
            'clicks' => StrictAnswer::count($row['clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['impressions'] ?? null),
        ];
    }

    /**
     * The countries a campaign has a price for; nothing for one that names
     * none, which isn't documented to be every country.
     *
     * @param  array<mixed>  $settings
     * @return non-empty-list<string>|null
     */
    private static function countriesOf(array $settings): ?array
    {
        $countries = is_array($settings['country'] ?? null) ? array_map(fn (int|string $code): string => strtoupper((string) $code), array_keys($settings['country'])) : [];

        return $countries !== [] && preg_grep('/\A[A-Z]{2}\z/', $countries) === $countries ? $countries : null;
    }

    /**
     * Everything an answer that comes in pages holds.
     *
     * @param  array<string, int|string>  $query
     * @param  array<string, mixed>|null  $body
     * @return list<mixed>
     *
     * @throws ConnectorException
     */
    private function everyOne(ConnectorSession $session, string $method, string $path, string $what, array $query = [], ?array $body = null): array
    {
        $all = [];

        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $data = $this->data($this->send($session, $method, $path, [...$query, 'limit' => self::PAGE, 'offset' => count($all)], $body));
            $found = is_array($data[$what] ?? null) ? array_values($data[$what]) : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
            $all = [...$all, ...$found];

            if (count($all) >= StrictAnswer::count($data['total'] ?? null)) {
                return $all;
            }

            if ($found === []) {
                break;
            }
        }

        // Fewer than it says there are, and no more to come.
        throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * Asked for by nothing but its number, so a refusal that isn't of the key
     * is of the campaign. A 403 may be another account's, named by a forged
     * click: a key that lost its rights is told by the spend, read first.
     */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected || $exception->httpStatus === 403;
    }

    /**
     * What an answer holds, or why it holds nothing.
     *
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function data(Response $response): array
    {
        $answer = $this->json($response);

        if (($answer['success'] ?? null) === false) {
            throw new ConnectorException($this->failureOf($response), self::codeOf($response));
        }

        return ($answer['success'] ?? null) === true && is_array($answer['data'] ?? null) ? $answer['data'] : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse, $response->status());
    }

    /** A refusal says its code beside its words, whatever it is sent with; a key it doesn't know is told by the words alone: "Your request was made with invalid credentials." */
    private function failureOf(Response $response): TrafficConnectorFailure
    {
        $said = $response->json('error.message');
        $code = self::codeOf($response);

        return match (true) {
            in_array($code, [401, 403], true), is_string($said) && preg_match('/credentials|unauthori[sz]ed/i', $said) === 1 => TrafficConnectorFailure::Auth,
            $code === 429 => TrafficConnectorFailure::RateLimited,
            $code >= 500 => TrafficConnectorFailure::Unavailable,
            default => TrafficConnectorFailure::Rejected,
        };
    }

    private static function codeOf(Response $response): int
    {
        foreach (['error.status', 'error.code'] as $where) {
            $code = $response->json($where);

            if (is_int($code) && $code >= 400 && $code < 600) {
                return $code;
            }
        }

        return $response->status();
    }

    /** Its limit isn't published: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }

    /**
     * @param  array<string, int|string>  $query
     * @param  array<string, mixed>|null  $body
     *
     * @throws ConnectorException
     */
    private function send(ConnectorSession $session, string $method, string $path, array $query = [], ?array $body = null): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client
            ->withHeaders(['X-Api-Key' => (string) $session->get('api_key')])
            ->withQueryParameters($query)
            ->send($method, self::BASE.$path, $body === null ? [] : ['json' => $body]));
    }
}
