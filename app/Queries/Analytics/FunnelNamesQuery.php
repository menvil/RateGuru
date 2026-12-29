<?php

namespace App\Queries\Analytics;

use App\Enums\AnalyticsDimension;
use App\Enums\GameFlowStepType;
use App\Enums\TrafficDevice;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalTier;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\Post;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Support\Analytics\AnalyticsSource;
use App\Support\Analytics\CampaignKey;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelNames;
use App\Support\Analytics\Funnels\FunnelWords;
use App\Support\Geo\Countries;
use Illuminate\Database\Eloquent\Collection;

/**
 * What everything funnels are narrowed to is called now (FunnelNames): each
 * kind read once for all the funnels given, and only the kinds they name.
 * The steps of a game's flow are read from every version of the game, since
 * a version keeps the flow it was published with. Reads only.
 */
final class FunnelNamesQuery
{
    /** @param  iterable<FunnelDefinition>  $funnels */
    public function of(iterable $funnels): FunnelNames
    {
        $posts = $games = $versions = $medals = $sources = $campaigns = $flows = [];

        foreach ($funnels as $funnel) {
            foreach ($funnel->steps as $step) {
                $posts[] = $step->numberOf('post');
                $games[] = $step->numberOf('game');
                $versions[] = $step->numberOf('version');
                $medals[] = $step->numberOf('medal');

                if ($step->wordOf('key') !== null) {
                    $flows[] = $step->numberOf('game');
                }
            }

            $audience = $funnel->audience;
            $posts[] = $audience->landing === 'post' ? $audience->landingId : null;
            $games[] = $audience->landing === 'game' ? $audience->landingId : null;
            $sources[] = $audience->source === null ? null : AnalyticsSource::paidSourceId($audience->source);
            $campaigns[] = $audience->campaign === null ? null : CampaignKey::paidCampaignId($audience->campaign);
        }

        return new FunnelNames(
            posts: $this->posts(self::ids($posts)),
            games: ($ids = self::ids($games)) === [] ? [] : Game::query()->whereKey($ids)->pluck('internal_name', 'id')->map(fn (mixed $name): string => (string) $name)->all(),
            versions: ($ids = self::ids($versions)) === [] ? [] : GameVersion::query()->whereKey($ids)->get(['id', 'number'])->mapWithKeys(fn (GameVersion $version): array => [(int) $version->id => $version->label()])->all(),
            medals: self::medals(self::ids($medals)),
            sources: ($ids = self::ids($sources)) === [] ? [] : TrafficSource::query()->whereKey($ids)->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all(),
            campaigns: ($ids = self::ids($campaigns)) === [] ? [] : TrafficCampaign::query()->whereKey($ids)->get(['id', 'name', 'external_id'])->mapWithKeys(fn (TrafficCampaign $campaign): array => [(int) $campaign->id => $campaign->label()])->all(),
            flowSteps: $flows === [] ? [] : $this->flowSteps(self::ids($flows)),
        );
    }

    /**
     * What the values a funnel is split by are called, and what each is of:
     * a source its group — Paid, Organic, Referral —, a paid campaign its source, one known by its
     * tag alone that.
     *
     * @param  list<string>  $values
     * @return array<string, array{label: string, meta: string|null}>
     */
    public function values(AnalyticsDimension $by, array $values): array
    {
        if ($by === AnalyticsDimension::Source) {
            $ids = self::ids(array_map(AnalyticsSource::paidSourceId(...), $values));
            $names = $ids === [] ? [] : TrafficSource::query()->whereKey($ids)->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all();
            $called = array_map(fn (string $key): array => ['label' => AnalyticsSource::label($key, $names), 'meta' => AnalyticsSource::group($key)], $values);
        } elseif ($by === AnalyticsDimension::Campaign) {
            $ids = self::ids(array_map(CampaignKey::paidCampaignId(...), $values));
            $campaigns = $ids === [] ? new Collection : TrafficCampaign::query()->whereKey($ids)->with('source')->get()->keyBy('id');
            $called = array_map(function (string $key) use ($campaigns): array {
                $campaign = $campaigns->get(CampaignKey::paidCampaignId($key) ?? 0);

                return ['label' => $campaign?->label() ?? CampaignKey::label($key), 'meta' => CampaignKey::paidCampaignId($key) === null ? 'A campaign tag' : $campaign?->source?->name];
            }, $values);
        } else {
            $called = array_map(fn (string $value): array => ['label' => match ($by) {
                AnalyticsDimension::Device => TrafficDevice::tryFrom($value)?->label() ?? $value,
                AnalyticsDimension::Country => Countries::name($value),
                AnalyticsDimension::Landing => FunnelWords::LANDINGS[$value] ?? $value,
                default => $value,
            }, 'meta' => null], $values);
        }

        return array_combine($values, $called);
    }

    /**
     * The titles of posts, by id, those without one left out.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function posts(array $ids): array
    {
        return $ids === [] ? [] : Post::query()->whereKey($ids)->whereNotNull('title')->pluck('title', 'id')->map(fn (mixed $title): string => (string) $title)->all();
    }

    /**
     * The steps of the games' flows, by the key they are recorded under:
     * their type, with the versions that have them while not every one does —
     * and, for what was recorded before steps had a key, each type by itself.
     *
     * @param  list<int>  $games
     * @return array<string, string>
     */
    public function flowSteps(array $games): array
    {
        $steps = [];

        foreach ($games === [] ? [] : GameVersion::query()->whereIn('game_id', $games)->orderBy('number')->get(['id', 'game_id', 'number', 'snapshot']) as $version) {
            $seen = [];

            foreach ($version->read()->flowSteps() as $step) {
                // A type met twice in one version is told apart by its place.
                $seen[$step->type->value] = ($seen[$step->type->value] ?? 0) + 1;
                $steps[$step->key]['label'] = $step->type->label().($seen[$step->type->value] > 1 ? ' '.$seen[$step->type->value] : '');
                $steps[$step->key]['versions'][] = $version->number;
            }
        }

        $names = array_map(fn (array $step): string => $step['label'].' · '.self::span($step['versions']), $steps);

        foreach (GameFlowStepType::cases() as $type) {
            $names['type:'.$type->value] = $type->label().' · recorded before its steps were told apart';
        }

        return $names;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{name: string, levels: array<int, string>}>
     */
    private static function medals(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return EngagementMedal::query()->whereKey($ids)->with('tiers')->get()
            ->mapWithKeys(fn (EngagementMedal $medal): array => [(int) $medal->id => ['name' => $medal->name, 'levels' => self::levels($medal)]])
            ->all();
    }

    /** @return array<int, string> a medal's levels by number, as the site calls them; none of a medal without */
    public static function levels(EngagementMedal $medal): array
    {
        return $medal->tiers->mapWithKeys(fn (EngagementMedalTier $tier): array => [$tier->position => (string) __('engagement.medals.tier.'.$tier->position, locale: 'en')])->all();
    }

    /**
     * The versions a step is of: “V2”, “V1–V3”, “V1–V3, V5”.
     *
     * @param  non-empty-list<int>  $versions  their numbers, in order
     */
    private static function span(array $versions): string
    {
        $runs = [];

        foreach ($versions as $number) {
            $last = array_key_last($runs);

            if ($last !== null && $runs[$last][1] === $number - 1) {
                $runs[$last][1] = $number;
            } else {
                $runs[] = [$number, $number];
            }
        }

        return implode(', ', array_map(fn (array $run): string => $run[0] === $run[1] ? 'V'.$run[0] : 'V'.$run[0].'–V'.$run[1], $runs));
    }

    /**
     * @param  list<int|null>  $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter($ids)));
    }
}
