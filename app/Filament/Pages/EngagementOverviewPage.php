<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementBoard;
use App\Models\EngagementChallengeEntry;
use App\Models\EngagementMedal;
use App\Models\EngagementProfile;
use App\Models\EngagementQuest;
use App\Models\EngagementTitle;
use App\Models\User;
use App\Queries\Translations\OutdatedProjectTranslationsQuery;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteBoards;
use App\Support\Locale\LocaleManager;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use LogicException;
use UnitEnum;

/**
 * Engagement → Overview (docs/admin/engagement.md, "Overview"): its figures —
 * members with XP, the quests and leaderboards running, members showing a
 * title — what is waiting on someone — Engagement off on the site, medals
 * waiting for a signal the site does not record yet, translations made from
 * English changed since, leaderboards closing within two days — the medals
 * earned most in the last 7 days, and the quests running.
 */
final class EngagementOverviewPage extends Page
{
    /** The Translation Center sections that are Engagement's. */
    private const array SECTIONS = [
        ProjectContentSection::EngagementMedals,
        ProjectContentSection::EngagementLevels,
        ProjectContentSection::EngagementCollections,
        ProjectContentSection::EngagementQuests,
        ProjectContentSection::EngagementChallenges,
        ProjectContentSection::EngagementBoards,
        ProjectContentSection::EngagementTitles,
    ];

    protected string $view = 'filament.pages.engagement-overview';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::ENGAGEMENT;

    protected static ?string $navigationLabel = 'Overview';

    protected static ?string $title = 'Engagement';

    protected static ?string $slug = 'engagement';

    protected static ?int $navigationSort = 5;

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $now = CarbonImmutable::now();
        $since = $now->subDays(7);
        $today = $now->utc()->format('Y-m-d');
        $medals = EngagementMedal::query()->withCount(['awards as lately' => fn ($query) => $query->where('awarded_at', '>=', $since)->whereNull('revoked_at')])
            ->orderByDesc('lately')->orderBy('name')->get();
        // Running as members see them: a board in a period, a seasonal quest in its season.
        $boards = EngagementBoard::query()->active()->get()->filter(fn (EngagementBoard $board): bool => self::periodOf($board, $now) !== null)->values();
        $quests = EngagementQuest::query()->active()->withCount(['offers as done' => fn ($query) => $query->where('completed_at', '>=', $since)])->orderBy('position')->orderBy('id')->get()
            ->filter(fn (EngagementQuest $quest): bool => $quest->kind !== EngagementQuest::SEASONAL || $quest->periodOn($today) !== null)->values();

        return [
            'members' => EngagementProfile::query()->where('xp', '>', 0)->count(),
            'quests' => $quests->count(),
            'boards' => $boards->count(),
            'titled' => User::query()->whereHas('shownTitle', fn ($title) => $title->where('status', EngagementTitle::ACTIVE))->count(),
            'attention' => $this->attention(array_values($medals->all()), array_values($boards->all()), $now),
            'earned' => $medals->filter(fn (EngagementMedal $medal): bool => (int) $medal->getAttribute('lately') > 0)->take(6)
                ->map(fn (EngagementMedal $medal): array => ['name' => $medal->name, 'count' => (int) $medal->getAttribute('lately'), 'href' => EngagementMedalPage::getUrl(['medal' => $medal->key])])->values()->all(),
            'running' => $quests->map(fn (EngagementQuest $quest): array => ['name' => $quest->name, 'kind' => EngagementQuest::KINDS[$quest->kind] ?? $quest->kind, 'done' => (int) $quest->getAttribute('done'), 'href' => EngagementQuestPage::getUrl(['quest' => $quest->key])])->all(),
        ];
    }

    /**
     * What is waiting on someone, each with where to go about it.
     *
     * @param  list<EngagementMedal>  $medals
     * @param  list<EngagementBoard>  $boards  the boards running now
     * @return list<array{icon: string, text: string, href: string}>
     */
    private function attention(array $medals, array $boards, CarbonImmutable $now): array
    {
        $items = [];

        if (! app(EngagementOnSite::class)->isOn()) {
            $items[] = ['icon' => 'eye-off', 'text' => 'Members do not see Engagement yet: it is switched on in Project settings.', 'href' => ProjectSettingsPage::getUrl()];
        }

        // As the Medals list says it.
        $waiting = array_values(array_filter($medals, fn (EngagementMedal $medal): bool => $medal->status !== EngagementMedal::ARCHIVED && EngagementMedalsPage::waiting($medal)));

        if ($waiting !== []) {
            $items[] = ['icon' => 'radio', 'text' => count($waiting).' '.(count($waiting) === 1 ? 'medal waits' : 'medals wait').' for a signal the site does not record yet: '.implode(', ', array_map(fn (EngagementMedal $medal): string => $medal->name, array_slice($waiting, 0, 3))).(count($waiting) > 3 ? ' and more' : '').'.', 'href' => EngagementSignalsPage::getUrl()];
        }

        $prizes = EngagementChallengeEntry::query()->where('prize', EngagementChallengeEntry::IN_REVIEW)->count();

        if ($prizes > 0) {
            $items[] = ['icon' => 'badge-check', 'text' => number_format($prizes).' challenge '.($prizes === 1 ? 'prize waits' : 'prizes wait').' for a check.', 'href' => EngagementPrizesPage::getUrl()];
        }

        [$outdated, $first] = $this->outdated();

        if ($outdated > 0 && $first !== null) {
            $items[] = ['icon' => 'languages', 'text' => number_format($outdated).' '.($outdated === 1 ? 'translation' : 'translations').' of Engagement’s names to update after their English changed.', 'href' => TranslationCenterPage::getUrl(['locale' => $first['locale'], 'section' => $first['section'], 'mode' => 'outdated'])];
        }

        foreach ($boards as $board) {
            $period = (string) self::periodOf($board, $now);
            $end = $board->bounds($period)[1];

            if ($end !== null && $end->lessThanOrEqualTo($now->addDays(2))) {
                // Counted as the site counts them: the members the board ranks.
                $players = app(SiteBoards::class)->summary($board, $period, null)['players'];
                $items[] = ['icon' => 'trophy', 'text' => "{$board->name} closes in ".SiteBoards::endsIn($board, $period, $now).' · '.number_format($players).' '.($players === 1 ? 'player' : 'players').'.', 'href' => EngagementBoardPage::getUrl(['board' => $board->key])];
            }
        }

        return $items;
    }

    /** A board's running period, or null — for a season not running, or a board that cannot be read. */
    private static function periodOf(EngagementBoard $board, CarbonImmutable $now): ?string
    {
        try {
            return $board->currentPeriod($now);
        } catch (LogicException) {
            return null;
        }
    }

    /**
     * The translations of Engagement's names made from English changed since, in the languages offered — as Languages
     * and Translation Center count them — and the first section and language with one, where the link opens.
     *
     * @return array{0: int, 1: array{section: string, locale: string}|null}
     */
    private function outdated(): array
    {
        $languages = array_keys(array_diff_key(app(LocaleManager::class)->enabled(), [TranslatableField::REFERENCE_LOCALE => true]));
        $total = 0;
        $first = null;

        foreach (self::SECTIONS as $section) {
            foreach (app(OutdatedProjectTranslationsQuery::class)->countsIn([$section], $languages) as $locale => $count) {
                $total += $count;
                $first ??= $count > 0 ? ['section' => $section->value, 'locale' => (string) $locale] : null;
            }
        }

        return [$total, $first];
    }
}
