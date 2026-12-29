<?php

namespace App\Livewire\Admin;

use App\Actions\Analytics\ArchiveFunnelAction;
use App\Actions\Analytics\DeleteFunnelAction;
use App\Actions\Analytics\UnarchiveFunnelAction;
use App\Enums\BuiltInGoal;
use App\Enums\FunnelOrder;
use App\Enums\FunnelTemplate;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Filament\Pages\Analytics\FunnelReadings;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Models\User;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelWords;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

/**
 * The list of Analytics → Funnels: the funnels administrators saved, the
 * latest first, then the site's own goals and what was archived, each folded
 * until asked for — with the steps, who enters, and how many entered and got
 * to the end in the page's period, beside the change against the one before.
 *
 * Counting one funnel takes seconds on a busy site, so the list is drawn at
 * once and its figures come after: those kept (FunnelReadings) with it, the
 * rest a few at a time, each request asking for the next (readNext()), the
 * period's own before those they are compared with. Refresh counts them all
 * again, and goes on where a request that failed left off. A funnel changed
 * is counted anew by itself, its version being part of what its figures are
 * held under. The period and what is listed stay as they were given: the
 * page draws another list for others, as one following them would be put
 * back by the answer to a count it asked for before.
 *
 * A funnel is archived, taken out of the archive and deleted here, at the
 * version its row was drawn at; built, edited and copied in the page's editor
 * (FunnelEditor). Every request asks again that the viewer may open Analytics.
 *
 * @phpstan-type Reading array{people: non-empty-list<int>, settled: non-empty-list<int>, open: int, seconds: list<int|null>, at: string}
 */
final class FunnelList extends Component
{
    /** How many funnels of their own are listed before Show more. */
    public const int PAGE = 25;

    /** How long one request goes on reading figures, in seconds, before it shows them and asks for the next. */
    private const float READING_SECONDS = 0.7;

    #[Locked]
    public string $period = AnalyticsPeriod::DEFAULT;

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    /** `goals` for the goals alone. */
    #[Locked]
    public string $only = '';

    public bool $builtIn = false;

    public bool $archived = false;

    #[Locked]
    public int $shown = self::PAGE;

    /** @var array<string, array{now?: Reading|false, before?: Reading|false}> the figures read so far, by funnel and version; false for those that couldn't be read */
    #[Locked]
    public array $figures = [];

    /** The days the figures are of. */
    #[Locked]
    public string $days = '';

    /** The moment Refresh was last pressed at: figures kept from before it don't count. */
    #[Locked]
    public string $since = '';

    /** How many times figures were asked for: another each time, so the next request follows every answer. */
    #[Locked]
    public int $asked = 0;

    /** @var Collection<int, Funnel>|null */
    private ?Collection $funnels = null;

    /** @var array<int, FunnelDefinition|InvalidFunnelException> */
    private array $counts = [];

    public function boot(): void
    {
        abort_unless(GrowthAnalyticsPage::canAccess(), 403);
    }

    public function toggleBuiltIn(): void
    {
        $this->builtIn = ! $this->builtIn;
    }

    public function toggleArchived(): void
    {
        $this->archived = ! $this->archived;
    }

    public function showMore(): void
    {
        $this->shown += self::PAGE;
    }

    /** The next of the figures not read yet, and those after it while they come quickly. */
    public function readNext(): void
    {
        $this->asked++;
        $period = $this->readPeriod();

        if (! app(AnalyticsRollupGate::class)->readsMoments()) {
            return;
        }

        $readings = app(FunnelReadings::class);
        $began = microtime(true);

        foreach ($this->unread($period) as [$key, $when, $funnel]) {
            try {
                $read = $readings->read($funnel, $period, $when === 'before', $this->refreshedAt());
            } catch (Throwable $failed) {
                // One funnel that can't be counted leaves the others theirs.
                report($failed);
                $read = null;
            }

            $this->figures[$key][$when] = $read === null ? false : self::held($read);

            if (microtime(true) - $began >= self::READING_SECONDS) {
                return;
            }
        }
    }

    public function refreshFigures(): void
    {
        $this->asked++;
        $this->since = CarbonImmutable::now('UTC')->toIso8601String();
        $this->figures = [];
    }

    #[On('funnels-changed')]
    public function funnelsChanged(): void
    {
        $this->funnels = null;
    }

    public function archive(mixed $id, mixed $version): void
    {
        $this->change($id, $version, fn (User $admin, int $funnel, int $version): Funnel => app(ArchiveFunnelAction::class)->handle($admin, $funnel, $version), 'archived');
    }

    public function unarchive(mixed $id, mixed $version): void
    {
        $this->change($id, $version, fn (User $admin, int $funnel, int $version): Funnel => app(UnarchiveFunnelAction::class)->handle($admin, $funnel, $version), 'is out of the archive');
    }

    /** Only marked, so the page offers Undo. */
    public function delete(mixed $id, mixed $version): void
    {
        $this->change($id, $version, fn (User $admin, int $funnel, int $version): Funnel => app(DeleteFunnelAction::class)->handle($admin, $funnel, $version), 'deleted', undo: true);
    }

    public function render(): View
    {
        $period = $this->readPeriod();
        $reads = app(AnalyticsRollupGate::class)->readsMoments();
        $groups = $this->groups();

        if ($reads) {
            $this->gather($period);
        }

        $listed = [...$groups['own'], ...$groups['builtIn'], ...$groups['archived']];
        $words = new FunnelWords(app(FunnelNamesQuery::class)->of(array_filter(array_map(fn (Funnel $funnel): FunnelDefinition|InvalidFunnelException => $this->counts($funnel), $listed), fn (FunnelDefinition|InvalidFunnelException $counts): bool => $counts instanceof FunnelDefinition)));
        $row = fn (Funnel $funnel): array => $this->row($funnel, $words, $period, $reads);
        $goalsOnly = $this->only === 'goals';
        $site = array_values(array_filter($groups['builtIn'], fn (Funnel $goal): bool => ! $goal->built_in?->isOfGame()));
        $game = array_values(array_filter($groups['builtIn'], fn (Funnel $goal): bool => (bool) $goal->built_in?->isOfGame()));

        return view('livewire.admin.funnel-list', [
            'goalsOnly' => $goalsOnly,
            'own' => array_map($row, $groups['own']),
            'more' => $groups['more'],
            'builtInCount' => count(BuiltInGoal::cases()),
            'builtInOpen' => $goalsOnly || $this->builtIn,
            'builtInGroups' => $groups['builtIn'] === [] ? [] : [
                ['title' => 'For the whole site · '.count($site), 'text' => 'They start at any arrival or at a sign-up.', 'rows' => array_map($row, $site)],
                ['title' => 'In a game · '.count($game), 'text' => 'They start when a game starts, whichever it is.', 'rows' => array_map($row, $game)],
            ],
            'archivedCount' => $groups['archivedCount'],
            'archivedRows' => array_map($row, $groups['archived']),
            'templates' => FunnelTemplate::cases(),
            'reads' => $reads,
            // One more request for as long as something is left to read.
            'waiting' => $reads ? count($this->unread($period)) : 0,
            'readAt' => $this->readAt($listed),
            'compared' => $period->previous() === null ? null : $period->comparison(),
        ]);
    }

    /**
     * What to list, of goals alone when asked: a page of the administrators'
     * own, and of the site's and the archived those unfolded.
     *
     * @return array{own: list<Funnel>, more: int, builtIn: list<Funnel>, archived: list<Funnel>, archivedCount: int}
     */
    private function groups(): array
    {
        $this->funnels ??= Funnel::query()->orderByDesc('id')->get();
        $goalsOnly = $this->only === 'goals';
        $of = fn (Closure $which): array => array_values($this->funnels->filter(fn (Funnel $funnel): bool => $which($funnel) && (! $goalsOnly || $funnel->is_goal))->all());
        $own = $of(fn (Funnel $funnel): bool => $funnel->built_in === null && ! $funnel->isArchived());
        $archived = $of(fn (Funnel $funnel): bool => $funnel->built_in === null && $funnel->isArchived());
        $builtIn = $goalsOnly || $this->builtIn ? $of(fn (Funnel $funnel): bool => $funnel->built_in !== null) : [];
        $order = array_flip(array_map(fn (BuiltInGoal $goal): string => $goal->value, BuiltInGoal::cases()));
        usort($builtIn, fn (Funnel $one, Funnel $other): int => ($order[$one->built_in?->value] ?? 0) <=> ($order[$other->built_in?->value] ?? 0));

        return [
            'own' => array_slice($own, 0, $this->shown),
            'more' => max(0, count($own) - $this->shown),
            'builtIn' => $builtIn,
            'archived' => $this->archived ? $archived : [],
            'archivedCount' => count($archived),
        ];
    }

    /** What a funnel counts, or why it can no longer be read. */
    private function counts(Funnel $funnel): FunnelDefinition|InvalidFunnelException
    {
        try {
            return $this->counts[$funnel->id] ??= $funnel->counts();
        } catch (InvalidFunnelException $invalid) {
            return $this->counts[$funnel->id] = $invalid;
        }
    }

    /**
     * What is listed and not read yet: every funnel's figures of the period,
     * then of the period before.
     *
     * @return list<array{0: string, 1: 'now'|'before', 2: FunnelDefinition}>
     */
    private function unread(AnalyticsPeriod $period): array
    {
        $groups = $this->groups();
        $unread = [];

        foreach ($period->previous() === null ? ['now'] : ['now', 'before'] as $when) {
            foreach ([...$groups['own'], ...$groups['builtIn'], ...$groups['archived']] as $funnel) {
                $counts = $this->counts($funnel);

                if ($counts instanceof FunnelDefinition && ! isset($this->figures[self::key($funnel)][$when])) {
                    $unread[] = [self::key($funnel), $when, $counts];
                }
            }
        }

        return $unread;
    }

    /** Fills in at once what is kept already of the figures not read yet. */
    private function gather(AnalyticsPeriod $period): void
    {
        $readings = app(FunnelReadings::class);

        foreach ($this->unread($period) as [$key, $when, $funnel]) {
            $kept = $readings->find($funnel, $period, $when === 'before', $this->refreshedAt());

            if ($kept !== null) {
                $this->figures[$key][$when] = self::held($kept);
            }
        }
    }

    /** The page's period, read for today; figures of other days are let go. */
    private function readPeriod(): AnalyticsPeriod
    {
        $period = GrowthAnalyticsPage::readPeriod($this->period, $this->from, $this->to);
        $days = implode(' ', [$period->fromDay, $period->toDay, $period->previous()?->fromDay, $period->previous()?->toDay]);

        if ($this->days !== $days) {
            [$this->days, $this->figures] = [$days, []];
        }

        return $period;
    }

    /** @return array<string, mixed> */
    private function row(Funnel $funnel, FunnelWords $words, AnalyticsPeriod $period, bool $reads): array
    {
        $counts = $this->counts($funnel);
        $held = $this->figures[self::key($funnel)] ?? [];
        $row = [
            'id' => $funnel->id,
            'version' => $funnel->lock_version,
            'name' => $funnel->name,
            'goal' => $funnel->is_goal,
            'builtIn' => $funnel->built_in !== null,
            'archived' => $funnel->isArchived(),
            'meta' => $funnel->built_in !== null ? 'Counts when '.$funnel->built_in->reached() : 'Saved '.$funnel->updated_at->format('d M Y'),
        ];

        if ($counts instanceof InvalidFunnelException) {
            return [...$row, 'broken' => 'It can no longer be counted: '.$counts->getMessage(), 'steps' => [], 'order' => '—', 'window' => '—', 'who' => '—', 'figures' => ['state' => 'none']];
        }

        return [
            ...$row,
            'broken' => null,
            'steps' => array_map(fn ($step): array => [...$words->step($step), 'line' => $words->line($step)], $counts->steps),
            'order' => $counts->order === FunnelOrder::InOrder ? 'In order' : 'Any order',
            'window' => $counts->window->short(),
            'who' => $words->who($counts->audience),
            'figures' => $reads ? self::figures($held['now'] ?? null, $held['before'] ?? null, $period->previous() !== null) : ['state' => 'none'],
        ];
    }

    /**
     * A funnel's cells: how many entered and got to the end, the share of
     * those whose time is over, and its change in percentage points.
     *
     * @param  Reading|false|null  $now  false when they couldn't be read, null while they are being
     * @param  Reading|false|null  $before
     * @return array<string, mixed>
     */
    private static function figures(array|false|null $now, array|false|null $before, bool $compared): array
    {
        if ($now === null || $now === false) {
            return ['state' => $now === null ? 'reading' : 'failed'];
        }

        $fewest = (int) config('analytics.row_min_denominator');
        $figures = FunnelFigures::fromArray($now);
        $share = $figures->conversion($fewest);
        $earlier = is_array($before) ? FunnelFigures::fromArray($before)->conversion($fewest) : null;
        $change = $share === null || $earlier === null ? null : round(100 * $share, 1) - round(100 * $earlier, 1);

        return [
            'state' => 'read',
            'entered' => number_format($figures->people[0]),
            'converted' => number_format($figures->converted()),
            'share' => match (true) {
                $figures->isTooEarly() => 'Too early',
                $share === null => '—',
                default => number_format(100 * $share, 1).'%',
            },
            'change' => match (true) {
                ! $compared, $before === false => ['text' => '—', 'tone' => ''],
                $before === null => null,
                $change === null => ['text' => '—', 'tone' => ''],
                round($change, 1) == 0.0 => ['text' => 'The same', 'tone' => ''],
                default => ['text' => ($change > 0 ? '+' : '−').number_format(abs($change), 1).' pts', 'tone' => $change > 0 ? 'up' : 'down'],
            },
        ];
    }

    /**
     * @param  Closure(User, int, int): Funnel  $change
     */
    private function change(mixed $id, mixed $version, Closure $change, string $done, bool $undo = false): void
    {
        $admin = auth()->user();

        if (! is_int($id) || ! is_int($version) || ! $admin instanceof User) {
            return;
        }

        try {
            $funnel = $change($admin, $id, $version);
        } catch (CannotManageTrafficException $exception) {
            // The list is drawn anew with it: what somebody else changed is on screen from now on.
            $this->dispatch('rg-admin-toast', message: $exception->isStale() ? 'Someone changed this funnel meanwhile. The list shows it as it is now.' : $exception->getMessage(), tone: 'error');

            return;
        }

        $this->dispatch('rg-admin-toast',
            message: '“'.$funnel->name.'” '.$done,
            tone: 'success',
            action: $undo ? ['label' => 'Undo', 'event' => 'restore-funnel', 'params' => ['id' => $funnel->id]] : null,
        );
    }

    /**
     * The moment the oldest of the figures on screen were read at: those of a
     * group folded since are kept, and on screen no more.
     *
     * @param  list<Funnel>  $listed
     */
    private function readAt(array $listed): ?string
    {
        $at = [];

        foreach ($listed as $funnel) {
            foreach ($this->figures[self::key($funnel)] ?? [] as $read) {
                if (is_array($read)) {
                    $at[] = $read['at'];
                }
            }
        }

        return $at === [] ? null : CarbonImmutable::parse(min($at))->utc()->format('H:i');
    }

    private function refreshedAt(): ?CarbonImmutable
    {
        return $this->since === '' ? null : CarbonImmutable::parse($this->since);
    }

    /**
     * @param  array{figures: FunnelFigures, readAt: CarbonImmutable}  $read
     * @return Reading
     */
    private static function held(array $read): array
    {
        return [...$read['figures']->toArray(), 'at' => $read['readAt']->toIso8601String()];
    }

    private static function key(Funnel $funnel): string
    {
        return $funnel->id.'.'.$funnel->lock_version;
    }
}
