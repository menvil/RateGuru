<?php

namespace App\Livewire\Admin;

use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitDetail;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Traffic sources' Latest clicks: the newest clicks on every network link,
 * read again every half minute while the block is on screen.
 *
 * A component of its own, so that it alone is read again: the rest of the
 * page — its figures, an open campaign, a filter half set — stays as it is
 * until the page is reloaded or a filter changes. It takes nothing from the
 * page, so nothing the page does redraws it. The clicks that came in since
 * the previous read are marked New until the next one.
 *
 * Every request checks that the viewer may still manage traffic sources.
 */
final class TrafficLatestClicks extends Component
{
    /** How many of the newest clicks the block shows. */
    public const ROWS = 7;

    /** Seconds between reads while the block is on screen. */
    public const POLL_SECONDS = 30;

    /** The newest click the previous read showed, 0 when it showed none; null before the first read. */
    #[Locked]
    public ?int $newestShown = null;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage-traffic-sources'), 403);
    }

    public function render(): View
    {
        $visits = TrafficVisit::query()->whereNotNull('source_id')->orderByDesc('id')->limit(self::ROWS)->get(['id', 'source_id', 'campaign_id', 'site_ref', 'zone_ref', 'creative_ref', 'cost', 'device', 'country', 'arrived_at']);
        $sources = TrafficSource::query()->whereKey($visits->pluck('source_id')->unique()->all())->get(['id', 'name', 'link_key'])->keyBy('id');
        $campaigns = TrafficCampaign::query()->whereKey($visits->pluck('campaign_id')->filter()->unique()->all())->get(['id', 'name', 'external_id'])->keyBy('id');
        $clickIds = TrafficVisitDetail::query()->whereIn('visit_id', $visits->pluck('id'))->pluck('click_id', 'visit_id');
        $previous = $this->newestShown;
        $this->newestShown = $visits->max('id') ?? $previous ?? 0;

        return view('livewire.admin.traffic-latest-clicks', [
            'clicks' => $visits->map(function (TrafficVisit $visit) use ($sources, $campaigns, $clickIds, $previous): array {
                $source = $sources->get($visit->source_id);
                $campaign = $visit->campaign_id === null ? null : $campaigns->get($visit->campaign_id);

                return [
                    'id' => $visit->id,
                    'new' => $previous !== null && $visit->id > $previous,
                    'at' => $visit->arrived_at,
                    'name' => implode(' · ', array_filter([$source?->name, $campaign === null ? null : ($campaign->name ?? 'Campaign '.$campaign->external_id)])),
                    'query' => '?'.http_build_query(array_filter([
                        'rg_src' => $source?->link_key,
                        'cid' => $clickIds[$visit->id] ?? null,
                        'campaign' => $campaign?->external_id,
                        'site' => $visit->site_ref,
                        'zone' => $visit->zone_ref,
                        'creative' => $visit->creative_ref,
                        'cost' => $visit->cost === null ? null : rtrim(rtrim((string) $visit->cost, '0'), '.'),
                    ], fn ($value): bool => $value !== null && $value !== '')),
                    'where' => ucfirst($visit->device->value).($visit->country !== null ? ' · '.$visit->country : ''),
                ];
            })->all(),
        ]);
    }
}
