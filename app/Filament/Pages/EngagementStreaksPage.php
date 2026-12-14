<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveStreakSettingsAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Queries\Engagement\EngagementMedalAwardsQuery;
use App\Queries\Engagement\StandingStreaksQuery;
use App\Support\Engagement\StreakSettings;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use UnitEnum;

/**
 * Engagement → Streaks (docs/admin/engagement.md, "Streaks"): what makes a
 * member's day count, the freezes, and the evening reminder, saved together
 * from the top bar (SaveStreakSettingsAction); and the Loyalty medals a streak
 * earns. The draft is `data`; `saved` what the server last saved.
 */
final class EngagementStreaksPage extends Page
{
    use ChangesEngagement;

    protected string $view = 'filament.pages.engagement-streaks';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::ENGAGEMENT;

    protected static ?string $navigationLabel = 'Streaks';

    protected static ?string $title = 'Streaks';

    protected static ?string $slug = 'engagement/streaks';

    protected static ?int $navigationSort = 40;

    /** @var array<string, mixed> the draft */
    public array $data = [];

    /** @var array<string, mixed> what is saved, as the draft holds it */
    #[Locked]
    public array $saved = [];

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    public function mount(): void
    {
        $this->data = $this->saved = self::draft(StreakSettings::current());
    }

    #[On('discard-engagement-streaks')]
    public function discard(): void
    {
        $this->data = $this->saved;
        $this->resetErrorBag();
    }

    #[On('save-engagement-streaks')]
    public function save(): void
    {
        $validated = $this->validate([
            // Only the acts there are: a key of none would pass "at least one" and leave none counted.
            'data.acts' => ['required', 'array:'.implode(',', array_keys(StreakSettings::ACTS))],
            'data.acts.*' => ['boolean'],
            'data.free_each_week' => ['required', 'integer', 'between:0,7'],
            'data.most_freezes' => ['required', 'integer', 'between:0,10'],
            'data.freeze_every_week_kept' => ['boolean'],
            'data.remind' => ['boolean'],
            'data.remind_at' => ['required', 'in:'.implode(',', StreakSettings::REMIND_AT)],
        ], [
            'data.free_each_week.*' => 'Enter a whole number from 0 to 7.',
            'data.most_freezes.*' => 'Enter a whole number from 0 to 10.',
        ])['data'];

        $acts = array_keys(array_filter($validated['acts']));

        if ($acts === []) {
            $this->addError('data.acts', 'A day has to count for something: switch at least one on.');

            return;
        }

        try {
            app(SaveStreakSettingsAction::class)->handle($this->engagementAdmin(), StreakSettings::fromArray([...$validated, 'acts' => $acts]));
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        }

        $this->data = $this->saved = self::draft(StreakSettings::fromArray([...$validated, 'acts' => $acts]));
        $this->dispatch('rg-admin-toast', message: 'Streak rules saved. They apply from now on; days already counted stay.', tone: 'success');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $byMedal = app(EngagementMedalAwardsQuery::class)->membersByMedal();

        $standing = app(StandingStreaksQuery::class)->figures(CarbonImmutable::now());
        // The days in a row a medal asks for, its streak row wherever it is among its rows — a vote count first and the
        // days in a row second is one too. A medal in tiers climbing that row asks for each tier's threshold instead.
        $days = function (EngagementMedal $medal): ?array {
            $rows = array_values(array_filter($medal->condition['rows'] ?? [], 'is_array'));
            $at = collect($rows)->search(fn (array $row): bool => ($row['signal'] ?? null) === 'streak.day' && ($row['count'] ?? null) === 'streak');

            if ($at === false) {
                return null;
            }

            $climbed = collect($rows)->search(fn (array $row): bool => ! ($row['not'] ?? false));

            return $medal->type === EngagementMedal::TIERS && $climbed === $at && $medal->tiers->isNotEmpty()
                ? $medal->tiers->sortBy('position')->map(fn ($tier): int => (int) $tier->threshold)->values()->all()
                : [(int) ($rows[$at]['value'] ?? 0)];
        };

        return [
            'onStreak' => $standing['count'],
            'longest' => $standing['longest'],
            // The last seven days, today one of them.
            'frozenThisWeek' => EngagementFact::query()->where('signal', 'day.frozen')->where('local_day', '>=', CarbonImmutable::now()->utc()->subDays(6)->format('Y-m-d'))->count(),
            'milestones' => EngagementMedal::query()->with('tiers')->get()
                ->filter(fn (EngagementMedal $medal): bool => $days($medal) !== null)
                ->sortBy(fn (EngagementMedal $medal): int => $days($medal)[0] ?? 0)
                ->map(fn (EngagementMedal $medal): array => [
                    'days' => implode(' · ', array_map(fn (int $count): string => number_format($count), $days($medal) ?? [])),
                    'name' => $medal->name,
                    'xp' => $medal->xp,
                    'have' => $byMedal[$medal->id] ?? 0,
                    'status' => $medal->status,
                    'href' => EngagementMedalPage::getUrl(['medal' => $medal->key]),
                ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private static function draft(StreakSettings $settings): array
    {
        return [
            'acts' => collect(array_keys(StreakSettings::ACTS))->mapWithKeys(fn (string $act): array => [$act => in_array($act, $settings->acts, true)])->all(),
            'free_each_week' => $settings->freeEachWeek,
            'most_freezes' => $settings->mostFreezes,
            'freeze_every_week_kept' => $settings->freezeEveryWeekKept,
            'remind' => $settings->remind,
            'remind_at' => $settings->remindAt,
        ];
    }
}
