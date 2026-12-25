<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * TrafficStars' API (https://docs.trafficstars.com): the API key exchanged
 * for a session of ten hours (SignsInForASession). `v2/campaigns/statistics`
 * takes one breakdown a call: a day by campaign, then each campaign that cost
 * something by ad spot — the finer of the two it is blocked by, and a spot is
 * one site's, so the site's spend is that of its spots' visits. Campaigns
 * come in a list, by their IDs. Sites and ad spots are put on a campaign's
 * blacklist and taken off it by their IDs, and read from the campaign.
 *
 * "Exclude" does two things (bulk spots targeting): it adds to the blacklist
 * of a RON campaign, and takes from the whitelist of one that has it, which
 * emptied pauses the campaign. So a campaign that lists what to allow, sites
 * or spots, and one on Prime or members area traffic, which has no blacklist,
 * are left alone.
 *
 * The account is in dollars: whatever is paid in is added "to the platform
 * in $" (help, payment options). Not documented, so taken for the likeliest:
 * that a day of the statistics is a day in UTC, as every time the API writes
 * is, and how many calls it takes. Unverified until checked on a real key.
 */
final class TrafficStarsConnector implements EditsBlockLists, ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use KeepsCampaignBlockLists;
    use SignsInForASession;

    private const string BASE = 'https://api.trafficstars.com';

    /** Campaigns asked for in a call: the page its other lists come in, should this one come in pages too. */
    private const int CAMPAIGNS_A_CALL = 20;

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        $account = $this->json($this->get($session, '/v2/userinfo/balance'));

        return new ConnectorAccount('TrafficStars account '.StrictAnswer::id($account['user_id'] ?? null), 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        // Every campaign of the account, not only those asked about: an ID made up in a click never gets the day refused.
        $day = $this->statistics($session, $networkDay, 'campaign');

        return SpendDayReport::campaignByCampaign(
            $campaignIds,
            array_column($day, 'amount', 'id'),
            fn (string $id): array => array_map(fn (array $row): array => [
                'site' => '',
                'zone' => $row['id'],
                'amount' => $row['amount'],
                'clicks' => $row['clicks'],
                'impressions' => $row['impressions'],
            ], $this->statistics($session, $networkDay, 'spot', $id)),
        );
    }

    /** Everything but the devices: they come as numbers, and only one of their names is documented. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        $found = [];

        // Without an ID of the network's — a number — the list would be of every campaign.
        foreach (array_chunk(array_filter($campaignIds, 'ctype_digit'), self::CAMPAIGNS_A_CALL) as $ids) {
            $answer = $this->json($this->get($session, '/v1.1/campaigns?'.implode('&', array_map(fn (string $id): string => 'id='.$id, $ids))));

            foreach (StrictAnswer::rows($answer['response'] ?? null) as $campaign) {
                $found[StrictAnswer::id($campaign['id'] ?? null)] = $campaign;
            }
        }

        $found = array_intersect_key($found, array_flip($campaignIds));
        $formats = $found === [] ? [] : array_column(StrictAnswer::rows($this->json($this->get($session, '/v1.1/ad_formats'))), 'name', 'id');
        $campaigns = [];

        foreach ($found as $id => $campaign) {
            // A price is for a thousand impressions or a click; what a CPA campaign pays for, an action, is no price of a visit.
            $bidModel = match ($campaign['pricing_model'] ?? null) {
                'cpm' => 'cpm',
                'cpc' => 'click',
                default => null,
            };
            $bid = $bidModel === null ? null : TrafficMoney::stored(StrictAnswer::amount($campaign['price'] ?? null), 6);
            $budget = StrictAnswer::amount($campaign['max_daily'] ?? 0);

            $campaigns[] = new NetworkCampaign(
                id: (string) $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                countries: $this->countries($campaign),
                format: isset($campaign['format_id'], $formats[$campaign['format_id']]) ? (string) $formats[$campaign['format_id']] : null,
                bidModel: $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                dailyBudget: (float) $budget > 0 ? TrafficMoney::stored($budget, 2) : null,
            );
        }

        return $campaigns;
    }

    public function blockLevels(): array
    {
        return [TrafficBlockLevel::Site, TrafficBlockLevel::Zone];
    }

    private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
    {
        // The network's IDs are numbers: one that isn't came with a click made up, and names no campaign.
        if (! ctype_digit($campaignId)) {
            throw new ConnectorException(TrafficConnectorFailure::Rejected, 404);
        }

        $campaign = $this->json($this->get($session, '/v1.1/campaigns/'.$campaignId));
        // Read whole before anything is judged by it: an answer without one of its lists is no campaign read.
        $allowed = [...$this->listed($campaign, 'enabled_applications'), ...$this->listed($campaign, 'spots')];
        $blocked = $this->listed($campaign, $level === TrafficBlockLevel::Site ? 'disabled_applications' : 'exclude_spots');

        if ($allowed !== [] || StrictAnswer::id($campaign['traffic_type'] ?? null) !== 'ron') {
            throw new ConnectorException(TrafficConnectorFailure::Unsupported);
        }

        return new CampaignBlockList($blocked);
    }

    private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
    {
        // An ID that is no number came with a click made up: it is not sent, and is not on the list read back.
        $add = array_values(array_filter($add, 'ctype_digit'));
        $address = fn (string $change): string => '/v1.1/campaigns/'.$campaignId.'/targeting/'.$change.'/'.($level === TrafficBlockLevel::Site ? 'sites' : 'spots');
        $status = $remove === [] ? null : $this->target($session, $address('include'), $remove);

        return [$add === [] ? $status : $this->target($session, $address('exclude'), $add), null];
    }

    /**
     * Sends sites or spots in one call; refused, each in a call of its own:
     * the API doesn't say whether one it no longer has gets the others
     * refused too.
     *
     * @param  non-empty-list<string>  $refs
     * @return int|null the last answer's HTTP status
     */
    private function target(ConnectorSession $session, string $path, array $refs): ?int
    {
        $send = fn (array $ids): callable => fn (): Response => $this->authed($session, fn (PendingRequest $client): Response => $client->patch(self::BASE.$path, ['ids' => array_map('intval', $ids)]));
        $status = $this->eachInTurn([$send($refs)]);

        return $status >= 400 && count($refs) > 1 ? $this->eachInTurn(array_map(fn (string $ref): callable => $send([$ref]), $refs)) : $status;
    }

    /**
     * A day of the statistics by one breakdown, its rows named by their `id`:
     * campaigns, those archived since among them, or one campaign's ad spots.
     *
     * @return list<array{id: string, amount: string, clicks: int, impressions: int}>
     */
    private function statistics(ConnectorSession $session, string $networkDay, string $by, ?string $campaignId = null): array
    {
        $answer = $this->json($this->authed($session, fn (PendingRequest $client): Response => $client->post(self::BASE.'/v2/campaigns/statistics', [
            'date_from' => $networkDay,
            'date_to' => $networkDay,
            'group_by' => $by,
            'show_archived' => true,
            ...($campaignId === null ? [] : ['campaigns' => [(int) $campaignId]]),
        ])));

        return array_map(fn (array $row): array => [
            'id' => StrictAnswer::id($row['id'] ?? null),
            'amount' => StrictAnswer::amount($row['costs'] ?? null),
            'clicks' => StrictAnswer::count($row['clicks'] ?? null),
            'impressions' => StrictAnswer::count($row['impressions'] ?? null),
        ], StrictAnswer::rows($answer['data'] ?? null));
    }

    /**
     * Where a campaign is shown: its countries, and those of its regions
     * ("US.1222"). Neither named is every country; a code that isn't one
     * leaves the list unread, never shorter than it is.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>|null
     */
    private function countries(array $campaign): ?array
    {
        if (! array_key_exists('countries', $campaign)) {
            return null;
        }

        $codes = array_map(fn (mixed $place): string => is_string($place) ? strtoupper(explode('.', $place)[0]) : '', [...(array) $campaign['countries'], ...(array) ($campaign['geo_targets'] ?? [])]);

        return preg_grep('/\A[A-Z]{2}\z/', $codes) === $codes ? array_values(array_unique($codes)) : null;
    }

    /**
     * The IDs a campaign lists, null there being none.
     *
     * @param  array<mixed>  $campaign
     * @return list<string>
     *
     * @throws ConnectorException
     */
    private function listed(array $campaign, string $key): array
    {
        $ids = array_key_exists($key, $campaign) ? $campaign[$key] ?? [] : null;

        return is_array($ids) ? array_values(array_map(StrictAnswer::id(...), $ids)) : throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }

    /** 403 is "no permission for this address": a campaign of someone else's. A key refused is a 401. */
    private function unknownCampaign(ConnectorException $exception): bool
    {
        return in_array($exception->httpStatus, [403, 404], true);
    }

    private function openSession(ConnectorSession $session): array
    {
        try {
            $login = $this->json($this->call(fn (PendingRequest $client): Response => $client->asForm()->post(self::BASE.'/v1/auth/token', ['grant_type' => 'refresh_token', 'refresh_token' => (string) $session->get('api_key')])));
        } catch (ConnectorException $exception) {
            // Whatever way it is refused — a missing key is with a 422 — signing in takes nothing but the key.
            throw $exception->failure === TrafficConnectorFailure::Rejected ? new ConnectorException(TrafficConnectorFailure::Auth, $exception->httpStatus) : $exception;
        }

        if (! is_string($login['access_token'] ?? null) || $login['access_token'] === '') {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
        }

        return ['token' => $login['access_token'], 'seconds' => StrictAnswer::count($login['expires_in'] ?? null)];
    }

    private function get(ConnectorSession $session, string $path): Response
    {
        return $this->authed($session, fn (PendingRequest $client): Response => $client->get(self::BASE.$path));
    }

    /** Its limit isn't published: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
