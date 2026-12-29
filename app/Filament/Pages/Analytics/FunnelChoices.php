<?php

namespace App\Filament\Pages\Analytics;

use App\Enums\GameStatus;
use App\Enums\TrafficSourceStatus;
use App\Models\EngagementMedal;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\Post;
use App\Models\TrafficSource;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Queries\Games\GamePostPickerQuery;
use App\Support\Analytics\AnalyticsFilter;
use App\Support\Analytics\AnalyticsSource;
use App\Support\Analytics\CampaignKey;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelStepDraft;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the funnel editor offers to narrow a step or who enters by: the games
 * not archived with their published versions and the steps of their flows, the
 * medals being given, the posts a search finds, the sources and campaigns the
 * page's own filters offer (AnalyticsView). What a funnel names already is
 * offered whatever became of it, so opening one never changes it. Reads only.
 *
 * @phpstan-import-type StepDraft from FunnelStepDraft
 */
final class FunnelChoices
{
    /** How many of the paid sources bought from are offered beside those the page's filter does. */
    private const int MOST_SOURCES = 200;

    public function __construct(
        private readonly FunnelNamesQuery $names,
        private readonly GamePostPickerQuery $posts,
        private readonly AnalyticsView $view,
    ) {}

    /**
     * @param  list<string>  $named  the games the funnel names already
     * @return array<int, string>
     */
    public function games(array $named): array
    {
        return Game::query()
            ->where(fn (Builder $games) => $games->where('status', '!=', GameStatus::Archived->value)->orWhereIn('id', self::ids($named)))
            ->orderBy('internal_name')->orderBy('id')->pluck('internal_name', 'id')
            ->map(fn (mixed $name): string => (string) $name)->all();
    }

    /**
     * The published versions of the games given, the latest first, and the
     * steps of their flows by the key each is recorded under.
     *
     * @param  list<string>  $games
     * @return array<int, array{versions: array<int, string>, flowSteps: array<string, string>}> by game
     */
    public function ofGames(array $games, bool $withFlow): array
    {
        $of = [];

        foreach (self::ids($games) as $game) {
            $of[$game] = [
                'versions' => GameVersion::query()->where('game_id', $game)->orderByDesc('number')->get(['id', 'number'])->mapWithKeys(fn (GameVersion $version): array => [(int) $version->id => $version->label()])->all(),
                'flowSteps' => $withFlow ? $this->names->flowSteps([$game]) : [],
            ];
        }

        return $of;
    }

    /**
     * @param  list<string>  $named  the medals the funnel names already
     * @return array<int, array{name: string, levels: array<int, string>}>
     */
    public function medals(array $named): array
    {
        return EngagementMedal::query()
            ->where(fn (Builder $medals) => $medals->where('status', EngagementMedal::ACTIVE)->orWhereIn('id', self::ids($named)))
            ->with('tiers')->orderBy('name')->orderBy('id')->get()
            ->mapWithKeys(fn (EngagementMedal $medal): array => [(int) $medal->id => ['name' => $medal->name, 'levels' => FunnelNamesQuery::levels($medal)]])
            ->all();
    }

    /**
     * Published posts a search finds: the one with the ID typed (`#123` or
     * `123`), then by words of the title or the author's name.
     *
     * @return array<int, string>
     */
    public function posts(string $search): array
    {
        $search = trim($search);
        $id = preg_match('/^#?([1-9]\d{0,17})$/D', $search, $typed) === 1 ? (int) $typed[1] : null;
        $found = $id === null ? [] : Post::query()->published()->whereKey($id)->get()->all();

        return collect([...$found, ...$this->posts->linkable($search)->all()])
            ->mapWithKeys(fn (Post $post): array => [(int) $post->id => trim('#'.$post->id.' '.$post->title)])
            ->all();
    }

    /**
     * The sources and the campaigns of the traffic chosen, the campaigns of
     * the source chosen, each with what it is called: those the page's
     * filters offer, whoever is chosen already, and every paid source still
     * bought from, though nobody came from it in the period.
     *
     * @return array{sources: array<string, string>, campaigns: array<string, string>}
     */
    public function origins(AnalyticsFilter $filter, string $traffic): array
    {
        $shell = $this->view->shell($filter, true, null);
        $of = fn (array $options, Closure $isPaid): array => array_filter(
            array_column($options, 'label', 'value'),
            fn (int|string $key): bool => (string) $key !== '' && self::isOfTraffic($isPaid((string) $key), $traffic),
            ARRAY_FILTER_USE_KEY,
        );
        $sources = $of($shell['sourceOptions'], self::isPaidSource(...));

        if ($traffic !== FunnelAudience::UNPAID) {
            foreach (TrafficSource::query()->where('status', TrafficSourceStatus::Active)->orderBy('name')->orderBy('id')->limit(self::MOST_SOURCES)->pluck('name', 'id') as $id => $name) {
                $sources[AnalyticsSource::paid((int) $id)] ??= AnalyticsSource::label(AnalyticsSource::paid((int) $id), [(int) $id => (string) $name]);
            }
        }

        return ['sources' => $sources, 'campaigns' => $of($shell['campaignOptions'], self::isPaidCampaign(...))];
    }

    /** Whether a source brings the traffic chosen, or nothing chosen says which. */
    public static function hasSource(string $traffic, string $source): bool
    {
        return $source === '' || self::isOfTraffic(self::isPaidSource($source), $traffic);
    }

    public static function hasCampaign(string $traffic, string $campaign): bool
    {
        return $campaign === '' || self::isOfTraffic(self::isPaidCampaign($campaign), $traffic);
    }

    private static function isPaidSource(string $key): bool
    {
        return AnalyticsSource::paidSourceId($key) !== null;
    }

    private static function isPaidCampaign(string $key): bool
    {
        return CampaignKey::paidCampaignId($key) !== null;
    }

    private static function isOfTraffic(bool $isPaid, string $traffic): bool
    {
        return match ($traffic) {
            FunnelAudience::PAID => $isPaid,
            FunnelAudience::UNPAID => ! $isPaid,
            default => true,
        };
    }

    /**
     * @param  list<string>  $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_map(intval(...), array_filter($ids, fn (string $id): bool => preg_match('/^[1-9]\d{0,17}$/D', $id) === 1))));
    }
}
