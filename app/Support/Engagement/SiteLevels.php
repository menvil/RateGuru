<?php

namespace App\Support\Engagement;

use App\Models\EngagementLadder;
use App\Models\EngagementLadderStep;
use App\Models\EngagementProfile;
use App\Support\Translations\TranslatableField;
use Illuminate\Support\Facades\Cache;

/**
 * The site's levels as members see them (docs/architecture/engagement.md, "On
 * the site"): each level's number, its name in the reader's language —
 * Translation Center's, or the English — and the XP it starts at; a member's
 * level with how far they are towards the next. Read from a cache, forgotten
 * whenever a level is saved (EngagementLadderStep).
 */
final class SiteLevels
{
    private const string CACHE_KEY = 'engagement.site_levels';

    /** @var list<array{position: int, threshold: int, name: string, translations: array<string, string>}>|null */
    private ?array $steps = null;

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** @return list<array{position: int, threshold: int, name: string, translations: array<string, string>}> */
    public function steps(): array
    {
        return $this->steps ??= Cache::remember(self::CACHE_KEY, 300, fn (): array => EngagementLadderStep::query()
            ->whereIn('ladder_id', EngagementLadder::query()->where('key', EngagementLadder::SITE)->select('id'))
            ->orderBy('position')
            ->get()
            ->map(fn (EngagementLadderStep $step): array => [
                'position' => $step->position,
                'threshold' => $step->threshold,
                'name' => $step->name,
                'translations' => is_array($step->name_translations) ? $step->name_translations : [],
            ])
            ->values()
            ->all());
    }

    /** A level's name in the language given — the page's by default — or the English where it has none. */
    public function name(int $level, ?string $locale = null): string
    {
        foreach ($this->steps() as $step) {
            if ($step['position'] === $level) {
                return TranslatableField::resolve($step['translations'], $step['name'], $locale);
            }
        }

        return '';
    }

    /**
     * A member's level, its name, their XP, and the next level with how far they are towards it — 0 to 100 — or none
     * at the top. Level 1 with no XP for a member who has none yet.
     *
     * @return array{level: int, name: string, xp: int, next: array{level: int, name: string, threshold: int, toGo: int}|null, progress: int}
     */
    public function of(?EngagementProfile $profile): array
    {
        $level = max(1, (int) ($profile->level ?? 1));
        $xp = (int) ($profile->xp ?? 0);
        $steps = $this->steps();
        $current = collect($steps)->firstWhere('position', $level);
        $next = collect($steps)->first(fn (array $step): bool => $step['position'] > $level);
        $from = (int) ($current['threshold'] ?? 0);

        return [
            'level' => $level,
            'name' => $this->name($level),
            'xp' => $xp,
            'next' => $next === null ? null : [
                'level' => $next['position'],
                'name' => $this->name($next['position']),
                'threshold' => $next['threshold'],
                'toGo' => max(0, $next['threshold'] - $xp),
            ],
            'progress' => $next === null ? 100 : (int) max(0, min(100, floor(($xp - $from) * 100 / max(1, $next['threshold'] - $from)))),
        ];
    }
}
