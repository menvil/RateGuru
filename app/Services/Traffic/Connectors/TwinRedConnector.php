<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * TwinRed's API (https://control.twinred.com/docs/api, shown to those signed
 * in): a client ID and secret sign in for a session of an hour
 * (SignsInForASession), and every address holds the advertiser's number. The
 * report takes several dimensions at once and gives no total, so a day is
 * read by campaign and site, then by campaign alone to hold the sites to. A
 * site is the report's `source_site`, the link's `{sourceSite}` by its name.
 *
 * Nothing is blocked: the API has no call for a campaign's sites.
 *
 * TwinRed's terms have an advertiser pay in dollars, and its panel counts in
 * them; the API names no currency. Not documented: the time zone of a day,
 * taken for UTC, in which the panel's reports are (the pictures in its guide
 * for publishers); how often the API may be called; and how the ID and secret
 * are sent — in the header by one part of the file, in the body by another, so
 * in both. Unverified until checked on the owner's key.
 */
final class TwinRedConnector implements ReadsCampaigns, ReadsSpend, TrafficNetworkConnector
{
    use CallsNetworkApi;
    use SignsInForASession;

    private const string BASE = 'https://control.twinred.com/api/v1';

    private const array FORMATS = [
        'popunder' => 'Popunder', 'interstitial' => 'Interstitial', 'tab' => 'Tab', 'banner' => 'Banner',
        'preroll' => 'Pre-roll', 'slider' => 'Video slider', 'outstream' => 'Outstream video',
    ];

    /** What a campaign's bid is for, by its `type`: a thousand impressions, or a click. A thousand views, or a conversion, is neither. */
    private const array BID_MODELS = ['cpm' => 'cpm', 'cpc' => 'click'];

    public function verify(ConnectorSession $session): ConnectorAccount
    {
        try {
            $answer = $this->json($this->get($session, '/advertisers/{advertiser}/balance'));
        } catch (ConnectorException $exception) {
            // An advertiser's number that isn't one, or isn't there: typed beside the key, and no good either.
            throw in_array($exception->httpStatus, [400, 404], true) ? new ConnectorException(TrafficConnectorFailure::Auth, $exception->httpStatus) : $exception;
        }

        StrictAnswer::amount($answer['balance'] ?? null);

        return new ConnectorAccount('TwinRed account', 'USD');
    }

    public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
    {
        if ($campaignIds === []) {
            return new SpendDayReport([], true);
        }

        $places = [];
        $costs = [];

        // By site first: a day still going on may cost more by the second call, never less, and is then not taken for whole.
        foreach ($this->report($session, $networkDay, ['campaign_id', 'source_site']) as $row) {
            $place = (array) ($row['dimensions'] ?? []);
            $places[StrictAnswer::id($place['campaign_id'] ?? null)][] = [
                'site' => StrictAnswer::place($place, 'source_site'),
                'zone' => '',
                'amount' => StrictAnswer::amount($row['measures']['cost'] ?? null),
                'clicks' => StrictAnswer::count($row['measures']['clicks'] ?? null),
                'impressions' => StrictAnswer::count($row['measures']['impressions'] ?? null),
            ];
        }

        foreach ($this->report($session, $networkDay, ['campaign_id']) as $row) {
            $costs[StrictAnswer::id($row['dimensions']['campaign_id'] ?? null)] = StrictAnswer::amount($row['measures']['cost'] ?? null);
        }

        return SpendDayReport::ofTwoReports($campaignIds, $costs, $places);
    }

    /** Everything but where it is shown, which the API doesn't say. */
    public function campaignDetails(): array
    {
        return TrafficCampaignDetail::besides([TrafficCampaignDetail::Countries, TrafficCampaignDetail::Devices]);
    }

    public function campaigns(ConnectorSession $session, array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $campaigns = [];

        foreach (StrictAnswer::rows($this->json($this->outsideTheReport(fn (): Response => $this->get($session, '/advertisers/{advertiser}/campaigns')))) as $campaign) {
            $id = StrictAnswer::id($campaign['id'] ?? null);

            if (! in_array($id, $campaignIds, true)) {
                continue;
            }

            $formats = array_filter((array) ($campaign['formats'] ?? []), 'is_string');
            $bidModel = self::BID_MODELS[$campaign['bid']['type'] ?? ''] ?? null;
            $bid = $bidModel === null ? null : TrafficMoney::stored(StrictAnswer::amount($campaign['bid']['price'] ?? null), 6);

            $campaigns[] = new NetworkCampaign(
                id: $id,
                name: isset($campaign['name']) ? (string) $campaign['name'] : null,
                format: $formats === [] ? null : implode(', ', array_map(fn (string $format): string => self::FORMATS[$format] ?? $format, $formats)),
                bidModel: $bidModel,
                bidMobile: $bid,
                bidDesktop: $bid,
                dailyBudget: $this->dailyBudget($campaign),
            );
        }

        return $campaigns;
    }

    /**
     * The one of a campaign's caps that is on money and on a day; nought,
     * none set, where it has none.
     *
     * @param  array<mixed>  $campaign
     *
     * @throws ConnectorException
     */
    private function dailyBudget(array $campaign): string
    {
        $daily = array_find(StrictAnswer::rows($campaign['caps'] ?? null), fn (array $cap): bool => ($cap['type'] ?? null) === 'budget' && ($cap['interval'] ?? null) === 'day');

        return TrafficMoney::stored($daily === null ? 0 : StrictAnswer::amount($daily['value'] ?? null), 2);
    }

    /**
     * What a day cost the advertiser, by these dimensions.
     *
     * @param  list<string>  $dimensions
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    private function report(ConnectorSession $session, string $networkDay, array $dimensions): array
    {
        // Named once for each, as the file has a list written, and not as PHP does.
        return StrictAnswer::rows($this->json($this->get($session, '/stats/advertisers/{advertiser}?dimensions='.implode('&dimensions=', $dimensions).'&startDate='.$networkDay.'&endDate='.$networkDay)));
    }

    /** @param  string  $path  with the advertiser's number in place of its {advertiser} */
    private function get(ConnectorSession $session, string $path): Response
    {
        $address = self::BASE.str_replace('{advertiser}', rawurlencode((string) $session->get('advertiser_id')), $path);

        return $this->authed($session, fn (PendingRequest $client): Response => $client->get($address));
    }

    private function openSession(ConnectorSession $session): array
    {
        $id = (string) $session->get('client_id');
        $secret = (string) $session->get('client_secret');

        try {
            $answer = $this->json($this->call(fn (PendingRequest $client): Response => $client->withBasicAuth($id, $secret)->asForm()->post(self::BASE.'/oauth2/token', [
                // OAuth's own word for it, which the file leaves out.
                'grant_type' => 'client_credentials',
                'client_id' => $id,
                'client_secret' => $secret,
            ])));
        } catch (ConnectorException $exception) {
            // How OAuth has a client it doesn't know refused.
            throw $exception->httpStatus === 400 ? new ConnectorException(TrafficConnectorFailure::Auth, 400) : $exception;
        }

        return ['token' => StrictAnswer::id($answer['access_token'] ?? null), 'seconds' => StrictAnswer::count($answer['expires_in'] ?? null)];
    }

    /** No limit is documented: two calls a second at most. */
    private function pauseBetweenCalls(): int
    {
        return 500;
    }
}
