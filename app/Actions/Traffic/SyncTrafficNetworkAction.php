<?php

namespace App\Actions\Traffic;

use App\Enums\TrafficActor;
use App\Enums\TrafficCampaignEventKind;
use App\Enums\TrafficCampaignStatus;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnectorFailure;
use App\Enums\TrafficDevice;
use App\Enums\TrafficLinkParam;
use App\Enums\TrafficSourceStatus;
use App\Enums\TrafficSpendOrigin;
use App\Models\TrafficApiConnection;
use App\Models\TrafficCampaign;
use App\Models\TrafficCampaignPrice;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\TrafficVisit;
use App\Services\Traffic\Connectors\ConnectorDescription;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\NetworkCampaign;
use App\Services\Traffic\Connectors\ReadsBlockLists;
use App\Services\Traffic\Connectors\ReadsCampaigns;
use App\Services\Traffic\Connectors\ReadsImpressionsByCountry;
use App\Services\Traffic\Connectors\ReadsSpend;
use App\Services\Traffic\Connectors\ReplacesBlockLists;
use App\Services\Traffic\TrafficPresetCatalog;
use App\Support\Traffic\Money\TrafficMoney;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One connection's turn with its network (docs/architecture/traffic.md,
 * "Sync"): spend for today and yesterday in the network's time zone,
 * yesterday closed once its figures came complete and six hours of the next
 * day have passed, then a few older days back to 30 before it was connected;
 * the campaigns' own details each turn, so a campaign that has just had its
 * first click is named within minutes — details that can't be read costing
 * only themselves; and every six hours each campaign's
 * block list, read and never written (ReadTrafficBlockListsAction), so what
 * was blocked or unblocked in the network's own panel shows — a list that
 * can't be read failing nothing but itself, short of a refused key, and
 * kept on the connection, with the campaign whose list it was, until a read
 * goes through; then RateGuru's own blocks queued for the running campaigns
 * they are missing from (QueueMissingTrafficBlocksAction), a campaign that
 * came since among them, for the next apply to send. A turn comes as often
 * as the network's description says — every five minutes, less often where
 * its limits are by the hour — and, for one that gives few reports an hour,
 * reads fewer of those days, each in its turn. Only campaigns RateGuru saw a click of are read and kept: a
 * network account can hold campaigns sent elsewhere. A failure waits longer
 * each time; a refused key, an account not in dollars or five failures
 * running need the administrator. A connection reconnected or disconnected
 * during a turn keeps its new state: how the turn went is the old
 * connection's.
 */
final class SyncTrafficNetworkAction
{
    private const int CLOSE_AFTER_HOURS = 6;

    /** Clicks a day has to have before a network that names no spend for it is doubted: a paused campaign's stray ones are nothing to pay for. */
    private const int CLICKS_TO_PAY_FOR = 20;

    private const int BACKFILL_PER_RUN = 3;

    private const int FAILURES = 5;

    private const int READ_LISTS_EVERY_HOURS = 6;

    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly ReplaceSpendSliceAction $slices,
        private readonly ReplaceSpendCountriesAction $countryFigures,
        private readonly RecordTrafficCampaignEventAction $history,
        private readonly ReadTrafficBlockListsAction $lists,
        private readonly QueueMissingTrafficBlocksAction $missing,
        private readonly TrafficPresetCatalog $presets,
    ) {}

    public function handle(TrafficApiConnection $connection, CarbonImmutable $now): void
    {
        $source = TrafficSource::query()->find($connection->source_id);

        if ($source === null || $source->status === TrafficSourceStatus::Ended) {
            return;
        }

        // The credentials as stored when the turn began: a reconnect stores new ones and a disconnect none, so a turn that outlived either is no longer the connection's.
        $fence = $connection->getRawOriginal('credentials');

        try {
            $session = new ConnectorSession($connection->credentials ?? []);
        } catch (DecryptException) {
            $this->failed($connection, $fence, new ConnectorException(TrafficConnectorFailure::CredentialsUnreadable), $now);

            return;
        }

        try {
            $connector = $this->registry->connector($connection->connector);
            $campaigns = TrafficCampaign::query()->where('source_id', $source->id)->pluck('id', 'external_id')->all();
            $missed = null;

            if ($connector instanceof ReadsSpend) {
                $missed = $this->spend($connector, $session, $connection, $source, array_map('strval', array_keys($campaigns)), $campaigns, $now);
            }

            if ($connector instanceof ReadsCampaigns) {
                // Details only for the campaigns still running: an archived one has nothing to sync.
                $running = array_values(TrafficCampaign::query()->where('source_id', $source->id)->where('status', '!=', TrafficCampaignStatus::Archived)->pluck('external_id')->map(fn ($id): string => (string) $id)->all());
                $details = $this->readCampaigns($connector, $session, $running, $connection);

                if ($details instanceof ConnectorException) {
                    // Said rather than a day's missing spend: kept on the connection, it is what keeps it from being reported at every turn.
                    $missed = $details->failure;
                } else {
                    $this->campaigns($details, $source, $now);
                    $connection->campaigns_synced_at = $now;
                }
            }

            // The campaigns' block lists, read and never written, every few hours: a call a campaign, and what they hold changes by hand.
            if ($connector instanceof ReadsBlockLists && ($connection->block_lists_read_at === null || $connection->block_lists_read_at->addHours(self::READ_LISTS_EVERY_HOURS)->lessThanOrEqualTo($now))) {
                // Lists written from what was read of them are another run's while it changes them: read at the next turn, then.
                $lock = $connector instanceof ReplacesBlockLists ? ReplaceCampaignBlockListAction::lock($connection) : null;

                if ($lock === null || $lock->get()) {
                    try {
                        $failure = $this->readLists((int) $source->id, $connector, $session, ConnectorDescription::of($connection->connector)->blockListsEveryMinutes);
                    } finally {
                        $lock?->release();
                    }

                    // Whose list couldn't be read, and why, for the source's Blocking pane — until a read goes through.
                    $connection->forceFill([
                        'block_lists_read_at' => $now,
                        'block_lists_error' => $failure?->failure->value,
                        'block_lists_error_campaign' => $failure?->campaignId,
                    ]);
                }
            }

            // RateGuru's own blocks are for every running campaign: one that came since — its first click — or whose list was just read
            // without one, nothing refused there, is sent it.
            $unread = $this->registry->replacesListsUnread($connection->connector);

            // The administrator's word as it is now: the turn may have begun before it was taken back.
            if (! $unread || TrafficApiConnection::query()->whereKey($connection->id)->where('may_replace_block_lists', true)->exists()) {
                // A campaign that missed one only because the network was slow or down is sent it again once a read of its list finds it isn't there,
                // or at once where no call shows it.
                $this->missing->handle((int) $source->id, $this->registry->blockLevels($connection->connector), $unread);
            }

            $this->settle($connection, $fence, fn (): array => [
                'credentials' => $session->changed() ? $session->credentials() : $connection->credentials,
                'status' => TrafficConnectionStatus::Connected,
                'last_synced_at' => $now,
                'next_sync_at' => $now->addMinutes(ConnectorDescription::of($connection->connector)->syncEveryMinutes),
                'failures' => 0,
                // What this turn went without — a day's spend, the campaigns' details — is said on the connection, which goes on as it was.
                'last_error' => $missed?->value,
            ]);
        } catch (ConnectorException $exception) {
            if ($session->changed()) {
                $connection->credentials = $session->credentials();
            }

            $this->failed($connection, $fence, $exception, $now);
        } catch (Throwable $exception) {
            // An answer that can't be read — a figure in words, a field of the wrong shape — is the network's: it backs off like any failure.
            report($exception);
            $this->failed($connection, $fence, new ConnectorException(TrafficConnectorFailure::UnexpectedResponse), $now);
        }
    }

    /**
     * @param  list<string>  $networkIds
     * @param  array<string, int>  $campaigns  by the network's ID
     * @return TrafficConnectorFailure|null why yesterday can't be closed yet, where the network said nothing was wrong
     */
    private function spend(ReadsSpend $connector, ConnectorSession $session, TrafficApiConnection $connection, TrafficSource $source, array $networkIds, array $campaigns, CarbonImmutable $now): ?TrafficConnectorFailure
    {
        $local = $now->setTimezone($source->reporting_timezone);
        $today = $local->toDateString();
        $yesterday = $local->subDay();
        $older = [];
        $firstVisit = TrafficVisit::query()->where('source_id', $source->id)->min('network_day');
        $cursor = $connection->backfill_cursor;

        $network = ConnectorDescription::of($connection->connector);
        $mostOlder = $network->daysATurn === null ? self::BACKFILL_PER_RUN : 1;

        // Reading back stops at yesterday, which is read anyway: every older day is read, the one before yesterday too.
        for ($n = 0; $cursor !== null && $n < self::BACKFILL_PER_RUN && count($older) < $mostOlder && $cursor < $yesterday->toDateString(); $n++) {
            if ($firstVisit === null || $cursor >= (string) $firstVisit) {
                $older[] = $cursor;
            }

            $cursor = CarbonImmutable::parse($cursor)->addDay()->toDateString();
        }

        $days = [$today, $yesterday->toDateString(), ...$older];

        // A network that gives few reports an hour is asked for some of the days, the next turn for the ones after them.
        if ($network->daysATurn !== null && $network->daysATurn < count($days)) {
            $from = $connection->day_turn % count($days);
            $days = array_slice([...$days, ...$days], $from, $network->daysATurn);
            $cursor = $older === [] || in_array($older[0], $days, true) ? $cursor : $older[0];
        }

        $complete = [];
        $costs = [];
        $sitesAlike = $this->namesSitesAlike($source);

        foreach ($days as $day) {
            $report = $connector->spendForDay($session, $day, $networkIds);
            $complete[$day] = $report->complete;

            // A day further back than the network's reports go, or one it says cost something and names no row of: what is known of it stands.
            if (! $report->told || ($report->rows === [] && ! $report->complete)) {
                continue;
            }

            $rows = [];

            foreach ($report->rows as $row) {
                if ($row['campaign'] !== '' && ! isset($campaigns[$row['campaign']])) {
                    continue;
                }

                $rows[] = ['campaign_id' => $row['campaign'] === '' ? null : $campaigns[$row['campaign']], 'site_ref' => $row['site'], 'zone_ref' => $row['zone'], 'amount' => $row['amount'], 'clicks' => $row['clicks'], 'impressions' => $row['impressions']];
            }

            $costs[$day] = array_any($rows, fn (array $row): bool => (float) $row['amount'] > 0);
            $rows = $sitesAlike ? $rows : self::withoutSites($rows);
            DB::transaction(fn () => $this->slices->handle((int) $source->id, $day, TrafficSpendOrigin::Api, $rows));
        }

        // Every day asked for was answered: the next turn goes on from here. Kept small, whatever number of days it is shared among.
        $connection->day_turn = ($connection->day_turn + count($days)) % 60;
        $closable = $now->greaterThanOrEqualTo($yesterday->addDay()->startOfDay()->addHours(self::CLOSE_AFTER_HOURS));

        // A yesterday this turn didn't read stands as it was left.
        if (isset($costs[$yesterday->toDateString()])) {
            $connection->unpaid_day = $closable && ! $costs[$yesterday->toDateString()] && $this->hadClicksToPayFor($source, $yesterday->toDateString()) ? $yesterday->toDateString() : null;
        }

        $unpaid = $connection->unpaid_day === $yesterday->toDateString();

        if ($closable && ! $unpaid && ($complete[$yesterday->toDateString()] ?? false)) {
            $connection->spend_closed_through = max((string) $connection->spend_closed_through, $yesterday->toDateString());
        }

        $connection->backfill_cursor = $cursor !== null && $cursor >= $yesterday->toDateString() ? null : $cursor;

        if ($connector instanceof ReadsImpressionsByCountry) {
            $this->countries($connector, $session, $connection, $source, $days, $networkIds, $campaigns, $yesterday->toDateString());
        }

        return $unpaid ? TrafficConnectorFailure::NoSpend : null;
    }

    /**
     * Whether a day the network names no spend for had clicks it must have
     * been paid for. A connector not yet checked on a real account may have
     * asked for the day in a way the network takes for another: its nothing
     * is doubted, and said so, where a checked one's is taken.
     */
    private function hadClicksToPayFor(TrafficSource $source, string $day): bool
    {
        return $source->connector !== null && ! $this->registry->verified($source->connector)
            && TrafficVisit::query()->where('source_id', $source->id)->where('network_day', $day)->whereNotNull('campaign_id')->count() >= self::CLICKS_TO_PAY_FOR;
    }

    /**
     * Whether a click of the source names its site as the network's report
     * does: by the token the source's preset has for it. The links of one
     * made before that token changed, or without it, bring another name or
     * none, and no click would match a site of the report.
     */
    private function namesSitesAlike(TrafficSource $source): bool
    {
        $preset = $this->presets->find($source->preset_key);
        $token = fn (mixed $params): ?string => collect(is_array($params) ? $params : [])->firstWhere('kind', TrafficLinkParam::Site->value)['token'] ?? null;

        return $preset === null || $token($source->link_params) === $token($preset['link_params'] ?? []);
    }

    /**
     * The figures by campaign and zone alone, which a click names the same
     * whatever it calls its site.
     *
     * @param  list<array{campaign_id: int|null, site_ref: string, zone_ref: string, amount: string, clicks: int|null, impressions: int|null}>  $rows
     * @return list<array{campaign_id: int|null, site_ref: string, zone_ref: string, amount: string, clicks: int|null, impressions: int|null}>
     */
    private static function withoutSites(array $rows): array
    {
        $sum = fn (?int $a, ?int $b): ?int => $a === null && $b === null ? null : (int) $a + (int) $b;
        $merged = [];

        foreach ($rows as $row) {
            $key = $row['campaign_id'].'|'.$row['zone_ref'];
            $same = $merged[$key] ?? null;
            $merged[$key] = $same === null ? [...$row, 'site_ref' => ''] : [
                ...$same,
                'amount' => TrafficMoney::stored(TrafficMoney::of($same['amount'])->plus(TrafficMoney::of($row['amount']))),
                'clicks' => $sum($same['clicks'], $row['clicks']),
                'impressions' => $sum($same['impressions'], $row['impressions']),
            ];
        }

        return array_values($merged);
    }

    /**
     * The same days' impressions by country, and a few older days each turn
     * from the first the API reported, so a connection made before this was
     * read catches up. Spend for the turn is already stored: a failure here
     * costs only these figures, and the older days are asked for again.
     *
     * @param  list<string>  $days
     * @param  list<string>  $networkIds
     * @param  array<string, int>  $campaigns  by the network's ID
     */
    private function countries(ReadsImpressionsByCountry $connector, ConnectorSession $session, TrafficApiConnection $connection, TrafficSource $source, array $days, array $networkIds, array $campaigns, string $yesterday): void
    {
        $cursor = $connection->country_cursor ?? TrafficSpendDay::query()
            ->where('source_id', $source->id)
            ->where('origin', TrafficSpendOrigin::Api)
            ->whereNotNull('reported_impressions')
            ->min('network_day');

        for ($n = 0; $cursor !== null && $n < self::BACKFILL_PER_RUN && $cursor < $yesterday; $n++) {
            $days[] = (string) $cursor;
            $cursor = CarbonImmutable::parse((string) $cursor)->addDay()->toDateString();
        }

        try {
            foreach (array_unique($days) as $day) {
                $rows = [];

                foreach ($connector->impressionsByCountry($session, $day, $networkIds) as $row) {
                    if (isset($campaigns[$row['campaign']])) {
                        $rows[] = ['campaign_id' => $campaigns[$row['campaign']], 'site_ref' => $row['site'], 'country' => $row['country'], 'impressions' => $row['impressions'], 'amount' => $row['amount']];
                    }
                }

                $this->countryFigures->handle((int) $source->id, $day, $rows);
            }
        } catch (ConnectorException) {
            return;
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        $connection->country_cursor = $cursor === null ? null : (string) $cursor;
    }

    /** @param  list<NetworkCampaign>  $networkCampaigns */
    private function campaigns(array $networkCampaigns, TrafficSource $source, CarbonImmutable $now): void
    {
        foreach ($networkCampaigns as $details) {
            DB::transaction(function () use ($details, $source, $now): void {
                $campaign = TrafficCampaign::query()->where('source_id', $source->id)->where('external_id', $details->id)->lockForUpdate()->first();

                if ($campaign === null) {
                    return;
                }

                $before = [$campaign->name, $campaign->bid_mobile, $campaign->bid_desktop, $campaign->daily_budget];
                $campaign->forceFill([
                    'name' => $details->name ?? $campaign->name,
                    'countries' => $details->countries ?? $campaign->countries,
                    'devices' => $details->devices ?? $campaign->devices,
                    'format' => $details->format ?? $campaign->format,
                    'bid_model' => $details->bidModel ?? $campaign->bid_model,
                    'bid_mobile' => $details->bidMobile ?? $campaign->bid_mobile,
                    'bid_desktop' => $details->bidDesktop ?? $campaign->bid_desktop,
                    'daily_budget' => $details->dailyBudget === null ? $campaign->daily_budget : (TrafficMoney::of($details->dailyBudget)->isPositive() ? $details->dailyBudget : null),
                    'synced_at' => $now,
                ])->save();

                if ($before[0] !== $campaign->name) {
                    $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Targeting, 'Named “'.$campaign->name.'” in the network', TrafficActor::NetworkApi);
                }

                foreach ([[TrafficDevice::Mobile, $before[1], $campaign->bid_mobile], [TrafficDevice::Desktop, $before[2], $campaign->bid_desktop]] as [$device, $old, $new]) {
                    if ($new !== null && (string) $old !== (string) $new) {
                        TrafficCampaignPrice::query()->create(['campaign_id' => $campaign->id, 'device' => $device, 'bid_model' => (string) $campaign->bid_model, 'price' => $new, 'effective_from' => $now, 'actor' => TrafficActor::NetworkApi]);
                        $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Bid, ucfirst($device->value).' bid changed in the network to '.$new, TrafficActor::NetworkApi);
                    }
                }

                if ((string) $before[3] !== (string) $campaign->daily_budget) {
                    $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Budget, $campaign->daily_budget === null ? 'Daily budget taken off in the network' : 'Daily budget changed in the network to '.$campaign->daily_budget, TrafficActor::NetworkApi);
                }
            });
        }
    }

    /**
     * The campaigns' own details, read beside the spend the turn is for: an
     * answer the site doesn't understand, or a refusal of one, costs only
     * them — the spend is kept, the blocks still go — and is reported once,
     * not at every turn. A refused key is the connection's to answer for, and
     * a network slow, down or busy is asked nothing more this turn.
     *
     * @param  list<string>  $campaignIds
     * @return list<NetworkCampaign>|ConnectorException the details, or why they couldn't be read
     *
     * @throws ConnectorException
     */
    private function readCampaigns(ReadsCampaigns $connector, ConnectorSession $session, array $campaignIds, TrafficApiConnection $connection): array|ConnectorException
    {
        try {
            return $connector->campaigns($session, $campaignIds);
        } catch (ConnectorException $exception) {
            if ($exception->failure->needsAttention() || $exception->failure->passes()) {
                throw $exception;
            }

            if ($connection->last_error !== $exception->failure->value) {
                report($exception);
            }

            return $exception;
        }
    }

    /**
     * The campaigns' block lists, read beside the spend the turn is for: a
     * list that can't be read — an answer of a shape RateGuru doesn't know,
     * the API down for it — changes nothing and fails nothing, and is read
     * again at the next read; only a key the network refused is the
     * connection's to answer for. Reported, never with the key, and given
     * back, naming the campaign whose list it was, for the source's
     * Blocking pane to say.
     *
     * @return ConnectorException|null why the read failed, or nothing once it went through
     *
     * @throws ConnectorException
     */
    private function readLists(int $sourceId, ReadsBlockLists $connector, ConnectorSession $session, ?int $everyMinutes): ?ConnectorException
    {
        try {
            $this->lists->handle($sourceId, $connector, $session, $everyMinutes);
        } catch (ConnectorException $exception) {
            if ($exception->failure->needsAttention()) {
                throw $exception;
            }

            report($exception);

            return $exception;
        }

        return null;
    }

    private function failed(TrafficApiConnection $connection, mixed $fence, ConnectorException $exception, CarbonImmutable $now): void
    {
        $this->settle($connection, $fence, function (TrafficApiConnection $current) use ($exception, $now): array {
            $failures = $current->failures + 1;

            return [
                'failures' => $failures,
                'last_error' => $exception->failure->value,
                'status' => $exception->failure->needsAttention() || $failures >= self::FAILURES ? TrafficConnectionStatus::NeedsAttention : TrafficConnectionStatus::Connected,
                // Never sooner than the network is asked when all goes well.
                'next_sync_at' => $now->addMinutes((int) max(ConnectorDescription::of($current->connector)->syncEveryMinutes, min(360, 15 * 2 ** ($failures - 1)))),
            ];
        });
    }

    /**
     * Writes how the turn went — with what it read along the way — on the
     * connection still locked as it was when the turn began. One reconnected
     * or disconnected meanwhile keeps its new state: the turn was the old
     * connection's. Never around a call to the network.
     *
     * @param  callable(TrafficApiConnection): array<string, mixed>  $outcome  given the locked row
     */
    private function settle(TrafficApiConnection $connection, mixed $fence, callable $outcome): void
    {
        DB::transaction(function () use ($connection, $fence, $outcome): void {
            $current = TrafficApiConnection::query()->whereKey($connection->id)->lockForUpdate()->first();

            if ($current === null || $current->status === TrafficConnectionStatus::Disconnected || $current->getRawOriginal('credentials') !== $fence) {
                return;
            }

            $connection->forceFill($outcome($current))->save();
        });
    }
}
