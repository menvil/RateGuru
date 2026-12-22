<?php

namespace App\Queries\Media;

use App\Models\EngagementMedal;
use App\Models\EngagementMedalTier;
use App\Models\Game;
use App\Models\GameContentSet;
use App\Models\GameResultProfile;
use App\Models\GameRoundOption;
use App\Models\StudioPlan;

/**
 * What else shows a picture besides posts and avatars, in the words an
 * administrator is told it in before the picture is erased: games it was
 * uploaded into, medals and Content Studio plans — everything
 * MediaReferenceChecker counts. Each shows it as missing afterwards.
 */
final readonly class OtherMediaUsesQuery
{
    /**
     * @param  list<int>  $assetIds
     * @return list<string>
     */
    public function of(array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }

        $sets = GameContentSet::query()
            ->whereHas('rounds', fn ($rounds) => $rounds->whereIn('id', GameRoundOption::query()->whereIn('asset_id', $assetIds)->select('round_id')))
            ->orWhereIn('id', GameResultProfile::query()->whereIn('share_asset_id', $assetIds)->select('content_set_id'))
            ->with('game')
            ->get();
        $covers = Game::query()->whereIn('cover_asset_id', $assetIds)->get();
        $medals = EngagementMedal::query()
            ->whereIn('art_asset_id', $assetIds)
            ->orWhereIn('id', EngagementMedalTier::query()->whereIn('art_asset_id', $assetIds)->select('medal_id'))
            ->get();
        $plans = StudioPlan::query()->whereIn('image_asset_id', $assetIds)->get();

        return [
            ...$covers->map(fn (Game $game): string => "The cover of the game “{$game->title}”"),
            ...$sets->map(fn (GameContentSet $set): string => "The game “{$set->game?->title}”, uploaded into its content “{$set->name}”"),
            ...$medals->map(fn (EngagementMedal $medal): string => "The medal “{$medal->name}”"),
            ...$plans->map(fn (StudioPlan $plan): string => 'Content Studio plan #'.$plan->id.($plan->title !== null && $plan->title !== '' ? " “{$plan->title}”" : '')),
        ];
    }
}
