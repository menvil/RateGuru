<?php

namespace App\Queries\Media;

use App\Enums\GameVersionStatus;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalTier;
use App\Models\Game;
use App\Models\GameContentSet;
use App\Models\GameResultProfile;
use App\Models\GameRoundOption;
use App\Models\GameVersion;
use App\Models\StudioPlan;
use Illuminate\Database\Eloquent\Builder;

/**
 * What else shows a picture besides posts and avatars, in the words an
 * administrator is told it in before the picture is erased: games it was
 * uploaded into — a draft's, and a published version's, which are not the
 * same once the draft has changed — medals and Content Studio plans:
 * everything MediaReferenceChecker counts. Each shows it as missing
 * afterwards.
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
            ->whereHas('rounds', fn (Builder $rounds) => $rounds->whereIn('id', GameRoundOption::query()->whereIn('asset_id', $assetIds)->select('round_id')))
            ->orWhereIn('id', GameResultProfile::query()->whereIn('share_asset_id', $assetIds)->select('content_set_id'))
            ->with('game')
            ->get();
        $covers = Game::query()->whereIn('cover_asset_id', $assetIds)->get();
        // Frozen with the picture, and given to players still: a version is stopped by a post that left, not by this.
        $versions = GameVersion::query()
            ->where('status', GameVersionStatus::Active)
            ->whereHas('assets', fn (Builder $assets) => $assets->withTrashed()->whereIn('media_assets.id', $assetIds))
            ->with('game')
            ->orderBy('number')
            ->get();
        $medals = EngagementMedal::query()
            ->whereIn('art_asset_id', $assetIds)
            ->orWhereIn('id', EngagementMedalTier::query()->whereIn('art_asset_id', $assetIds)->select('medal_id'))
            ->get();
        $plans = StudioPlan::query()->whereIn('image_asset_id', $assetIds)->get();

        return [
            ...$covers->map(fn (Game $game): string => "The cover of the game “{$game->title}”"),
            ...$sets->map(fn (GameContentSet $set): string => "The game “{$set->game?->title}”, uploaded into its content “{$set->name}”"),
            ...$versions->map(fn (GameVersion $version): string => "{$version->label()} of the game “{$version->game?->title}”, which players go on being given without it"),
            ...$medals->map(fn (EngagementMedal $medal): string => "The medal “{$medal->name}”"),
            ...$plans->map(fn (StudioPlan $plan): string => "Content Studio plan #{$plan->id}, with its texts and its reading of the photo; its planned comments stay"),
        ];
    }
}
