<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * AdsCompass' API, by the file its panel shows once signed in ("ADMY API v3",
 * after the panel's maker). The key goes in the address, as `token`. A POST
 * reads; a PUT and a DELETE change. The file gives names and numbers without
 * saying what they stand for: that is taken from the script of the panel
 * (https://platform.adscompass.com), which shows the same ones. In a report
 * `balance` is what was spent, and `price` what the conversions brought.
 *
 * A day is read by campaign, then each campaign that cost something by source,
 * which is a site here.
 *
 * A campaign has lists of sources, all of them to block or all to allow
 * (`optlist_source_id_type`): plain ones, written whole, and "smart" ones,
 * changed a source at a time. Any other campaign may have the same lists, and
 * nothing says which do. So what RateGuru blocks goes to a smart list it makes
 * for that campaign alone, found again by its name, and a source let go comes
 * off whichever holds it.
 *
 * The panel has a setting to send a campaign's creatives back to moderation
 * when its filters change. Whether it is on, and whether lists are among those
 * filters, isn't known: so a campaign is changed once, to give it its own
 * list, in the fields that differ alone, and after that only what is on the
 * list.
 *
 * The network keeps every balance in dollars
 * (https://adscompass.com/blog/popunder-ads), and the API names no currency.
 * Not documented, and guessed: that its days are UTC ones, as the panel counts
 * them, that a refused key is answered with 401 or 403, and how often the API
 * may be called. Unverified until checked on the owner's key.
 */
final class AdsCompassConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;

    private const string BASE = 'https://backapi.space/api/v4/api';

    /** The formats as the panel numbers them (`traffic_type`). */
    private const array FORMATS = [0 => 'Popunder', 2 => 'Push', 3 => 'Native', 4 => 'Banner', 5 => 'Video', 8 => 'In-page push', 10 => 'Telegram video', 12 => 'Telegram rewarded post'];

    /** What a campaign's choice of countries, or its lists of sources, are for: nothing, being shown there alone, or everywhere else. */
    private const int OFF = 0;

    private const int ONLY = 1;

    private const int ALL_BUT = 2;

    /** The one kind of smart list there is: of sources. */
    private const int OF_SOURCES = 1;

    /** A source's ID: its lists hold one a line. */
    private const string SOURCE = '/\A[^\s\\\\]+\z/';

    /** The highest number a campaign may have. */
    private const int MOST_ID = 2_147_483_647;

    /** Rows asked for at a time, one of the sizes the API takes. */
    private const int PAGE = 5_000;

    /** Pages an answer may take before it is taken for one that never ends. */
    private const int MOST_PAGES = 100;

    /** Sources sent in a call; the network says no most. */
    private const int SOURCES_A_CALL = 200;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $profile = $this->data($this->send($session, 'GET', '/profile/'));
        $id = StrictAnswer::id($profile['id'] ?? null);

        return new ConnectorAccount((string) ($profile['name'] ?? '') ?: 'AdsCompass account '.$id, 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        $campaigns = $this->numbers($campaignIds, self::MOST_ID);

        if ($campaigns === []) {
            return new SpendDayReport([], true);
        }

        $day = ['from' => $networkDay, 'to' => $networkDay];
        // Of every campaign of the account: an ID made up in a click never gets the day refused.
        $answer = $this->json($this->send($session, 'GET', '/campaigns/report/bydatecampaigns', $day));
        $rows = array_map(fn (array $row): array => ($row['date'] ?? null) === $networkDay
            ? ['campaign' => StrictAnswer::id($row['campaign_id'] ?? null), 'site' => '', 'zone' => '', ...$this->figures($row)]
            : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse), $this->rows($answer));
        $spent = SpendDayReport::ofAccount($rows, $answer['total']['balance'] ?? null, $campaigns);
        $report = SpendDayReport::campaignByCampaign($campaigns, array_column($spent->rows, 'amount', 'campaign'), fn (string $id): array => $this->bySource($session, [...$day, 'campaign_id' => $id]));

        // A campaign the day left out is short in no campaign's own sources, only in the account's total.
        return $spent->complete ? $report : new SpendDayReport($report->rows, false);
    }

    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::cases();
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $asked = $this->numbers($campaignIds, self::MOST_ID);
        $campaigns = [];

        // Those deleted there among them.
        foreach ($asked === [] ? [] : $this->everyOne($session, 'POST', '/campaigns/', ['id' => array_map('intval', $asked), 'archive' => 1, 'fields' => ['id', 'name', 'traffic_type', 'geo_filter_map_type', 'geo_filter_map', 'filter_platforms', 'payment_type', 'price', 'daily_budget']]) as $campaign) {
            $id = StrictAnswer::id($campaign['id'] ?? null);

            if (! in_array($id, $asked, true)) {
                continue;
            }

            // The panel asks for the price of a click, or of a thousand impressions.
            $model = match ($campaign['payment_type'] ?? null) {
                0 => 'cpm',
                1 => 'click',
                default => null,
            };
            $bid = $model === null ? null : TrafficMoney::stored(StrictAnswer::amount($campaign['price'] ?? null), 6);

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: match ($campaign['geo_filter_map_type'] ?? null) {
                    self::OFF => [],
                    self::ONLY => self::countries($campaign['geo_filter_map'] ?? null),
                    default => null,
                },
                // 0 is every device and 4 every one but TVs; the rest have TVs among them, which no visit is counted by.
                devices: match ($campaign['filter_platforms'] ?? null) {
                    0, 4 => [],
                    1 => ['desktop'],
                    2 => ['mobile'],
                    default => null,
                },
                format: self::FORMATS[$campaign['traffic_type'] ?? -1] ?? null,
                bidModel: $model,
                bidMobile: $bid,
                bidDesktop: $bid,
                dailyBudget: StrictAnswer::dailyBudget($campaign, 'daily_budget'),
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
        if ($this->numbers([$campaignId], self::MOST_ID) === []) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $campaign = $this->data($this->outsideTheReport(fn (): Response => $this->send($session, 'POST', '/campaigns/'.$campaignId, ['fields' => ['id', 'optlist_source_id_type', 'optlist_source_id', 'smart_opt_list_source_id']])));

        if (StrictAnswer::id($campaign['id'] ?? null) !== $campaignId) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        $for = $campaign['optlist_source_id_type'] ?? null;

        if ($for !== self::ALL_BUT) {
            return match ($for) {
                // Lists it may still have block nothing, and are taken from it with its first block, never switched on by it.
                self::OFF => new CampaignBlockList([], ['campaign' => $campaign, 'plain' => [], 'smart' => []]),
                self::ONLY => throw new ConnectorException(TrafficConnectorFailure::Unsupported),
                default => throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse),
            };
        }

        $plain = $smart = [];

        try {
            foreach (self::listed($campaign, 'optlist_source_id') as $id) {
                $list = $this->data($this->outsideTheReport(fn (): Response => $this->send($session, 'POST', '/opt-lists/'.$id)));
                $plain[$id] = ['name' => StrictAnswer::id($list['name'] ?? null), 'sources' => self::sourcesOf($list)];
            }

            foreach (self::listed($campaign, 'smart_opt_list_source_id') as $id) {
                $smart[$id] = array_map(fn (array $item): string => StrictAnswer::id($item['value'] ?? null), $this->everyOne($session, 'POST', '/smart-opt-lists/'.$id.'/items'));
            }
        } catch (ConnectorException $exception) {
            // It is the list that was refused, not the campaign: one not read, never a campaign there is none of.
            throw $exception->failure === TrafficConnectorFailure::Rejected ? new ConnectorException(TrafficConnectorFailure::UnexpectedResponse) : $exception;
        }

        return new CampaignBlockList(array_values(array_unique(array_merge([], ...array_column($plain, 'sources'), ...array_values($smart)))), ['campaign' => $campaign, 'plain' => $plain, 'smart' => $smart]);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        ['campaign' => $campaign, 'plain' => $plain, 'smart' => $smart] = $list->from;
        $rewrites = [];

        foreach ($plain as $id => ['name' => $name, 'sources' => $sources]) {
            $left = array_values(array_diff($sources, $remove));

            // The panel takes no list without a source: one refused as it loses its last keeps it, and is read back with it.
            if ($left !== $sources) {
                $rewrites[] = fn (): Response => $this->change($session, 'PUT', '/opt-lists/'.$id, ['name' => $name, 'value' => implode("\n", $left)]);
            }
        }

        $status = $this->eachInTurn($rewrites);

        foreach ($smart as $id => $sources) {
            $status = $this->byHalvesWhereRefused(array_values(array_intersect($remove, $sources)), fn (array $some): Response => $this->change($session, 'DELETE', '/smart-opt-lists/'.$id.'/items', ['value' => $some]), self::SOURCES_A_CALL) ?? $status;
        }

        // One written as no source is came with a click made up: it is not sent, and is not on the list read back.
        $add = array_values(preg_grep(self::SOURCE, $add) ?: []);

        if ($add === []) {
            return [$status, null];
        }

        $own = $this->ownList($session, $campaignId, array_keys($smart));
        $id = $own ?? $this->newList($session, $campaignId);
        $status = $this->byHalvesWhereRefused($add, fn (array $some): Response => $this->change($session, 'PUT', '/smart-opt-lists/'.$id.'/items', ['value' => $some]), self::SOURCES_A_CALL);

        // The campaign gets it once it holds what it is for, beside the lists it had. What isn't sent stays: the panel changes a price by itself so.
        if ($own === null) {
            $lists = ['optlist_source_id_type' => self::ALL_BUT, 'optlist_source_id' => array_keys($plain), 'smart_opt_list_source_id' => [...array_keys($smart), $id]];
            $status = $this->change($session, 'PUT', '/campaigns/'.$campaignId, array_filter($lists, fn (mixed $value, string $field): bool => $value !== ($campaign[$field] ?? []), ARRAY_FILTER_USE_BOTH))->status();
        }

        return [$status, null];
    }

    /**
     * The list made for this campaign's blocks, where the campaign still has
     * it. One taken from it in the panel would bring back what was blocked
     * before: another is made then.
     *
     * @param  list<int>  $smart  the smart lists the campaign has
     */
    private function ownList(ConnectorSession $session, string $campaignId, array $smart): ?int
    {
        foreach ($smart === [] ? [] : $this->everyOne($session, 'POST', '/smart-opt-lists/', ['id' => $smart, 'fields' => ['id', 'name']]) as $list) {
            if (($list['name'] ?? null) === self::listFor($campaignId) && in_array($list['id'] ?? null, $smart, true)) {
                return $list['id'];
            }
        }

        return null;
    }

    private function newList(ConnectorSession $session, string $campaignId): int
    {
        // Never cleared by itself, which a list may be every so many days.
        $list = $this->data($this->change($session, 'PUT', '/smart-opt-lists/', ['type' => self::OF_SOURCES, 'name' => self::listFor($campaignId), 'period_clean' => 0]));

        return StrictAnswer::count($list['id'] ?? null);
    }

    private static function listFor(string $campaignId): string
    {
        return site_name().': blocked in campaign '.$campaignId;
    }

    /**
     * The lists a campaign has of a kind, by their IDs.
     *
     * @param  array<mixed>  $campaign
     * @return list<int>
     *
     * @throws ConnectorException
     */
    private static function listed(array $campaign, string $kind): array
    {
        $ids = array_key_exists($kind, $campaign) ? $campaign[$kind] ?? [] : null;

        return is_array($ids) ? array_values(array_map(StrictAnswer::count(...), $ids)) : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /**
     * What a plain list blocks: a source a line, and nothing while it is
     * switched off.
     *
     * @param  array<mixed>  $list
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private static function sourcesOf(array $list): array
    {
        $sources = is_string($list['value'] ?? null) ? array_values(array_filter(array_map('trim', explode("\n", $list['value'])), fn (string $source): bool => $source !== '')) : null;

        // Lines cut otherwise would be one source to it, and be written back so.
        if ($sources === null || preg_grep(self::SOURCE, $sources) !== $sources) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return ($list['active'] ?? null) === false ? [] : $sources;
    }

    /**
     * The countries a campaign is for, which its places are kept under.
     *
     * @return non-empty-list<string>|null
     */
    private static function countries(mixed $places): ?array
    {
        $codes = is_array($places) ? array_map('strval', array_keys($places)) : [];

        return $codes !== [] && preg_grep('/\A[A-Z]{2}\z/', $codes) === $codes ? $codes : null;
    }

    /**
     * A campaign's day by source, but for those that only asked for an ad:
     * they sent nobody and cost nothing.
     *
     * @param  array<string, string>  $asked
     * @return list<array{site: string, zone: string, amount: string, clicks: int, impressions: int}>
     *
     * @throws ConnectorException
     */
    private function bySource(ConnectorSession $session, array $asked): array
    {
        $rows = array_map(
            fn (array $row): array => ['site' => StrictAnswer::id($row['source_id'] ?? null), 'zone' => '', ...$this->figures($row)],
            $this->everyOne($session, 'GET', '/campaigns/report/bysources', [...$asked, 'sort.field' => 'source_id']),
        );

        return array_values(array_filter($rows, fn (array $row): bool => $row['clicks'] > 0 || $row['impressions'] > 0 || TrafficMoney::of($row['amount'])->isPositive()));
    }

    /**
     * What a row of a report says was paid for.
     *
     * @param  array<mixed>  $row
     * @return array{amount: string, clicks: int, impressions: int}
     *
     * @throws ConnectorException
     */
    private function figures(array $row): array
    {
        return [
            'amount' => StrictAnswer::amount($row['balance'] ?? null),
            'clicks' => StrictAnswer::count($row['clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['imps'] ?? null),
        ];
    }

    /**
     * Every row of an answer that comes in pages.
     *
     * @param  'GET'|'POST'  $method
     * @param  array<string, mixed>  $asked
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function everyOne(ConnectorSession $session, string $method, string $path, array $asked = []): array
    {
        $all = [];

        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $paged = $method === 'GET' ? ['pagination.page' => $page, 'pagination.perpage' => self::PAGE] : ['pagination' => ['page' => $page, 'perpage' => self::PAGE]];
            $read = fn (): Response => $this->send($session, $method, $path, [...$asked, ...$paged]);
            // What is read with GET is a report, which answers for the key.
            $answer = $this->json($method === 'GET' ? $read() : $this->outsideTheReport($read));
            $found = $this->rows($answer);
            $all = [...$all, ...$found];

            if (count($all) >= StrictAnswer::count($answer['pagination']['total'] ?? null)) {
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
     * What an answer lists under `data`, null where the panel takes it for
     * nothing: how many there are, or what they cost, is said beside it.
     *
     * @param  array<mixed>  $answer
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function rows(array $answer): array
    {
        return StrictAnswer::rows(array_key_exists('data', $answer) ? $answer['data'] ?? [] : null);
    }

    /**
     * The one thing an answer is about, under `data`.
     *
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function data(Response $response): array
    {
        $data = $this->json($response)['data'] ?? null;

        return is_array($data) ? $data : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse, $response->status());
    }

    /** Asked for by nothing but its number, so a refusal that isn't of the key is of the campaign: how one the account doesn't have is refused isn't documented. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return $exception->failure === TrafficConnectorFailure::Rejected;
    }

    /**
     * A change of a list, or of which ones a campaign has.
     *
     * @param  'PUT'|'DELETE'  $method
     * @param  array<string, mixed>  $body
     *
     * @throws ConnectorException
     */
    private function change(ConnectorSession $session, string $method, string $path, array $body): Response
    {
        return $this->outsideTheReport(fn (): Response => $this->send($session, $method, $path, $body));
    }

    /**
     * @param  array<string, mixed>  $asked  in the address of a GET, in the body of any other
     *
     * @throws ConnectorException
     */
    private function send(ConnectorSession $session, string $method, string $path, array $asked = []): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $client
            ->withQueryParameters(['token' => (string) $session->get('api_key'), ...($method === 'GET' ? $asked : [])])
            // Never `[]`: the body is an object, empty or not.
            ->send($method, self::BASE.$path, $method === 'GET' ? [] : ['json' => (object) $asked]));
    }

    /** Its limit isn't published: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
