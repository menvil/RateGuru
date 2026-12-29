<?php

namespace App\Queries\Traffic;

use App\Enums\TrafficCampaignStatus;
use App\Models\TrafficCampaign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The networks' campaigns as Traffic sources → Campaigns lists them: of every
 * source or of one, in the stage chosen, the newest first. Every table of the
 * tab lists the same ones.
 */
final class CampaignsInStageQuery
{
    /** How many campaigns of a stage are listed, the newest first. */
    public const int MOST = 300;

    /** @var list<string> the stages a campaign can be listed under: `all` for every one not archived */
    public const array STAGES = ['all', 'test', 'optimise', 'scale', 'paused', 'new', 'archived'];

    /** The stage a campaign is listed under: a running one given none yet is testing. */
    public static function stageOf(TrafficCampaign $campaign): string
    {
        return match (true) {
            $campaign->status === TrafficCampaignStatus::Archived => 'archived',
            $campaign->status === TrafficCampaignStatus::New => 'new',
            default => $campaign->stage->value ?? 'test',
        };
    }

    /**
     * @param  string  $stage  one of STAGES
     * @param  int|null  $campaignId  that campaign alone, however many are newer
     * @return Collection<int, TrafficCampaign>
     */
    public function newest(?int $sourceId, string $stage, ?int $campaignId = null): Collection
    {
        return TrafficCampaign::query()
            ->when($sourceId !== null, fn (Builder $query) => $query->where('source_id', $sourceId))
            ->when($campaignId !== null, fn (Builder $query) => $query->whereKey($campaignId))
            ->tap(fn (Builder $query) => match ($stage) {
                'all' => $query->where('status', '!=', TrafficCampaignStatus::Archived),
                'archived' => $query->where('status', TrafficCampaignStatus::Archived),
                'new' => $query->where('status', TrafficCampaignStatus::New),
                default => $query->whereNotIn('status', [TrafficCampaignStatus::New, TrafficCampaignStatus::Archived])
                    ->where(fn (Builder $of) => $of->where('stage', $stage)->when($stage === 'test', fn (Builder $test) => $test->orWhereNull('stage'))),
            })
            ->orderByDesc('first_click_at')
            ->orderByDesc('id')
            ->limit(self::MOST)
            ->get();
    }
}
