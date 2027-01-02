<?php

namespace App\Support\Engagement;

use App\Enums\UserRole;
use App\Models\EngagementCollection;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\User;
use App\Queries\Engagement\EngagementConditionQuery;
use App\Queries\Engagement\EngagementMedalAwardsQuery;
use App\Support\Locale\LocalNumber;
use App\Support\Locale\PluralSelector;
use App\Support\Media\MedalArtPresenter;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * The medals as members see them (docs/architecture/engagement.md, "On the
 * site"): a medal's name and description in the reader's language — a tier's
 * threshold in place of `{count}` — its picture, and how rare it is; a
 * member's showcase, collection by collection, the medals they have in colour,
 * those they have not yet greyed, and a hidden one they have not earned a
 * silhouette. Only medals members can see: switched on, or archived and had —
 * never a draft.
 */
final class SiteMedals
{
    private const string NEXT_KEY = 'engagement.next_medals.';

    /** @var array<int, int>|null members who have each medal, by medal id: read once a request */
    private ?array $members = null;

    private ?int $memberCount = null;

    public function __construct(
        private readonly MedalArtPresenter $art,
        private readonly EngagementMedalAwardsQuery $awards,
        private readonly EngagementConditionQuery $conditions,
    ) {}

    /**
     * A medal as a member reads it, at a tier (0 for one without tiers, or the first tier's threshold for "how").
     *
     * @return array{id: int, key: string, name: string, description: string, tier: int, tierName: string|null, art: string|null, artAvif: string|null, rarity: float, hidden: bool}
     */
    public function present(EngagementMedal $medal, int $tier = 0, int $size = 96): array
    {
        $tierRow = $tier > 0 ? $medal->tiers->firstWhere('position', $tier) : null;
        $threshold = $tierRow->threshold ?? $medal->tiers->first()?->threshold;
        $description = TranslatableField::resolve($medal->description_translations, (string) $medal->description);
        // The language the description is in: the reader's where it has one — as resolve() chose it, even one that reads
        // as the English does — or English.
        $translated = app()->getLocale() !== TranslatableField::REFERENCE_LOCALE && trim((string) $medal->description) !== ''
            && TranslatableField::isPresent($medal->description_translations[app()->getLocale()] ?? null);
        $in = $translated ? app()->getLocale() : TranslatableField::REFERENCE_LOCALE;

        return [
            'id' => (int) $medal->id,
            'key' => $medal->key,
            'name' => TranslatableField::resolve($medal->name_translations, $medal->name),
            'description' => $threshold === null ? $description : self::counted($description, (int) $threshold, $in),
            'tier' => $tier,
            'tierName' => $tier > 0 ? (string) __('engagement.medals.tier.'.$tier) : null,
            'art' => $this->art->url($tierRow->artAsset ?? $medal->artAsset, $size),
            'artAvif' => $this->art->avifUrl($tierRow->artAsset ?? $medal->artAsset, $size),
            'rarity' => $this->rarity((int) $medal->id),
            'hidden' => (bool) $medal->hidden,
        ];
    }

    /** How long the members who have each medal, and how many members there are, are held: a share moves slowly. */
    private const int RARITY_HELD_FOR = 300;

    /**
     * A tier's description with its threshold: the form for the number where the text gives several, separated by |
     * as Laravel's own plural lines are — "Cast {count} vote|Cast {count} votes" — by the rules of the language the text
     * is in, then `{count}` filled in as that language writes it.
     */
    public static function counted(string $text, int $count, string $locale): string
    {
        // By the site's own plural rules (PluralSelector), which know the languages Laravel's do not — Montenegrin as
        // Serbian — and the form chosen without the spaces around a `|`.
        if (str_contains($text, '|')) {
            $text = trim((new PluralSelector)->choose($text, $count, $locale));
        }

        return str_replace('{count}', LocalNumber::format($count, $locale), $text);
    }

    /** The share of members who have a medal, any tier of it, to one decimal. */
    public function rarity(int $medalId): float
    {
        $this->members ??= Cache::remember('engagement.medal_holders', self::RARITY_HELD_FOR, fn (): array => $this->awards->membersByMedal());
        $this->memberCount ??= (int) Cache::remember('engagement.medal_members', self::RARITY_HELD_FOR, fn (): int => User::query()->where('role', UserRole::User->value)->whereNull('anonymized_at')->count());

        return $this->memberCount === 0 ? 0.0 : round(($this->members[$medalId] ?? 0) * 100 / $this->memberCount, 1);
    }

    /**
     * A member's showcase: each collection in its order with its medals — what they have, at the highest tier, in
     * colour; what they have not, greyed, a hidden one a silhouette — and how many of its medals they have.
     *
     * @return list<array{name: string, earned: int, total: int, medals: list<array<string, mixed>>}>
     */
    public function showcase(User $user, ?User $viewer = null): array
    {
        $had = EngagementMedalAward::query()->where('user_id', $user->id)->whereNull('revoked_at')->get(['medal_id', 'tier'])
            ->groupBy('medal_id')
            ->map(fn (Collection $awards): array => ['tier' => (int) $awards->max('tier')]);
        // Switched on, or archived and had — never a draft, had or not.
        $medals = EngagementMedal::query()->with(['artAsset.variants', 'tiers.artAsset.variants'])
            ->where(fn ($query) => $query->where('status', EngagementMedal::ACTIVE)
                ->orWhere(fn ($archived) => $archived->where('status', EngagementMedal::ARCHIVED)->whereIn('id', $had->keys())))
            ->orderBy('id')
            ->get()
            ->groupBy(fn (EngagementMedal $medal): int => (int) $medal->collection_id);
        // What the viewer has of them, read once: whose pages they may open.
        $viewerHas = match (true) {
            $viewer === null => [],
            $viewer->id === $user->id => array_fill_keys($had->keys()->all(), true),
            default => array_fill_keys(EngagementMedalAward::query()->where('user_id', $viewer->id)->whereNull('revoked_at')
                ->whereIn('medal_id', $medals->flatten()->pluck('id'))->pluck('medal_id')->map(fn (mixed $id): int => (int) $id)->all(), true),
        };
        $showcase = [];

        foreach (EngagementCollection::query()->orderBy('position')->orderBy('id')->get() as $collection) {
            $inIt = $medals->get($collection->id, collect());

            if ($inIt->isEmpty()) {
                continue;
            }

            $showcase[] = [
                'name' => TranslatableField::resolve($collection->name_translations, $collection->name),
                'earned' => $inIt->filter(fn (EngagementMedal $medal): bool => $had->has($medal->id))->count(),
                'total' => $inIt->count(),
                'medals' => array_values($inIt->map(function (EngagementMedal $medal) use ($had, $viewer, $viewerHas): array {
                    $mine = $had->get($medal->id);

                    return [
                        ...$this->present($medal, $mine['tier'] ?? 0),
                        'earned' => $mine !== null,
                        // A hidden medal not earned shows nothing of itself.
                        'silhouette' => $mine === null && $medal->hidden,
                        // Its page, where the viewer may open it.
                        'linked' => self::visibleTo($medal, $viewer, isset($viewerHas[$medal->id])),
                    ];
                })->all()),
            ];
        }

        return $showcase;
    }

    /**
     * The medals a member is closest to — not hidden, earned by a condition that counts "at least", the next tier of
     * one in tiers — with how far they are: the closest first, a few at most. Held a few minutes a member.
     *
     * @return list<array<string, mixed>>
     */
    public function nextFor(User $user, CarbonImmutable $now, int $most = 3): array
    {
        $rows = Cache::remember(self::NEXT_KEY.$user->id, 300, function () use ($user, $now): array {
            $had = EngagementMedalAward::query()->where('user_id', $user->id)->get(['medal_id', 'tier'])->groupBy('medal_id')->map(fn (Collection $awards): int => (int) $awards->max('tier'));
            $next = [];

            foreach (EngagementMedal::query()->active()->where('hidden', false)->whereNotNull('condition')->whereIn('type', [EngagementMedal::ONCE, EngagementMedal::TIERS])->with('tiers')->get() as $medal) {
                if (! $medal->openAt($now)) {
                    continue;
                }

                $tier = 0;

                if ($medal->type === EngagementMedal::TIERS) {
                    $tier = $medal->tiers->first(fn ($each): bool => $each->position > ($had[$medal->id] ?? 0))?->position;

                    if ($tier === null) {
                        continue;
                    }
                } elseif ($had->has($medal->id)) {
                    continue;
                }

                try {
                    $condition = $tier > 0 ? $medal->conditionAt((int) $medal->tiers->firstWhere('position', $tier)->threshold) : $medal->parsedCondition();
                } catch (InvalidArgumentException) {
                    continue;
                }

                $first = collect($this->conditions->progress($user, $condition, $now))->first(fn (array $row): bool => ! $row['row']->not);

                if ($first === null || $first['row']->op !== 'gte' || $first['row']->value < 1) {
                    continue;
                }

                $counted = min((int) ($first['counted'] ?? 0), $first['row']->value);
                $next[] = ['medal' => (int) $medal->id, 'tier' => $tier, 'counted' => $counted, 'needed' => $first['row']->value, 'share' => $counted / $first['row']->value];
            }

            usort($next, fn (array $a, array $b): int => $b['share'] <=> $a['share']);

            return $next;
        });
        // As they are now: one switched off or hidden since the list was held is not shown.
        $medals = EngagementMedal::query()->active()->where('hidden', false)->with(['artAsset.variants', 'tiers.artAsset.variants'])
            ->whereKey(array_column($rows, 'medal'))->get()->keyBy('id');

        return array_values(collect($rows)->filter(fn (array $row): bool => $medals->has($row['medal']) && $row['share'] < 1)->take($most)
            ->map(fn (array $row): array => [...$this->present($medals[$row['medal']], $row['tier'], 48), 'counted' => $row['counted'], 'needed' => $row['needed'], 'progress' => (int) floor($row['share'] * 100)])
            ->all());
    }

    /**
     * Whether a viewer may open a medal's page: one switched on and not hidden by anyone; a hidden one, or one archived,
     * only by who has it; a draft by nobody.
     *
     * @param  bool|null  $viewerHasIt  whether the viewer has it, where the caller read it already
     */
    public static function visibleTo(EngagementMedal $medal, ?User $viewer, ?bool $viewerHasIt = null): bool
    {
        if ($medal->status === EngagementMedal::DRAFT) {
            return false;
        }

        if ($medal->status === EngagementMedal::ACTIVE && ! $medal->hidden) {
            return true;
        }

        return $viewer !== null && ($viewerHasIt
            ?? EngagementMedalAward::query()->where('user_id', $viewer->id)->where('medal_id', $medal->id)->whereNull('revoked_at')->exists());
    }

    /** The medals a member is closest to are read again: a medal or a tier earned leaves the list. */
    public static function forgetNext(int $userId): void
    {
        Cache::forget(self::NEXT_KEY.$userId);
    }
}
