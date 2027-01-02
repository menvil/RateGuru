<?php

namespace App\Livewire\Admin;

use App\Enums\AnalyticsDimension;
use App\Enums\FunnelOrder;
use App\Enums\TrafficDevice;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Filament\Pages\Analytics\FunnelReadings;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Queries\Analytics\FunnelPeopleQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelCrowd;
use App\Support\Analytics\Funnels\FunnelCrowdList;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelPeopleChoice;
use App\Support\Analytics\Funnels\FunnelPeopleReport;
use App\Support\Analytics\Funnels\FunnelSplit;
use App\Support\Analytics\Funnels\FunnelWords;
use App\Support\Analytics\JourneyTimeline;
use App\Support\Analytics\LandingRoute;
use App\Support\Geo\Countries;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Analytics → Funnels → a step of a funnel: its people in a drawer over the
 * funnel's screen (FunnelScreen) — who stopped after it, or who got to the
 * end —: how many, who they are by source, device, country and landing page,
 * and the people themselves, fifty a page, the latest first, narrowed to any
 * of those or a day, or one found by their ID; each leads to their journey.
 *
 * Built for a hundred thousand people as for ten: the drawer is drawn at
 * once, what each step's people are is counted once for every step, and the
 * list is kept whole (FunnelReadings), so another page reads that page
 * alone. The page keeps in its address what is looked at here
 * (FunnelPeopleChoice), told after each change without asking it for
 * anything, so a reload, or coming back from a journey, finds it again.
 *
 * @phpstan-type Person array{journey: string|null, visitor: string|null, user: int|null, visit: array<string, mixed>|null, started: CarbonImmutable, last: CarbonImmutable}
 */
class FunnelPeople extends Component
{
    /** What the drawer shows, in the order it is counted: who the people of each step are, and the list, by all it is narrowed to. */
    private const array WANTED = ['people', 'crowd'];

    /** @var array<string, string> what the list can be narrowed to */
    private const array ONLY = ['source' => 'source', 'device' => 'device', 'country' => 'country', 'landing' => 'landing', 'day' => 'day'];

    #[Locked]
    public int $funnelId = 0;

    #[Locked]
    public string $period = AnalyticsPeriod::DEFAULT;

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    /** @var array<string, string> what is looked at (FunnelPeopleChoice) */
    #[Locked]
    public array $choice = [];

    /** The person whose journey was come back from: the focus is on them again. */
    #[Locked]
    public string $at = '';

    /** What the list's pickers show, by ONLY: as the browser sends it, read by FunnelPeopleChoice. */
    public mixed $only = [];

    /** The ID a person is looked for by, as typed. */
    public mixed $q = '';

    /** @var list<string> which of WANTED couldn't be read */
    #[Locked]
    public array $failed = [];

    /** How many times figures were asked for: another each time, so the next request follows every answer. */
    #[Locked]
    public int $asked = 0;

    /** @var array<string, array{people?: FunnelSplit, crowd?: FunnelCrowdList, readAt: CarbonImmutable}> what this request read, whether or not it is kept */
    private array $read = [];

    /** The Refresh all this request reads is of (FunnelReadings::refreshed()). */
    private ?string $since = null;

    private ?Funnel $funnel = null;

    private ?AnalyticsPeriod $days = null;

    public function boot(): void
    {
        abort_unless(GrowthAnalyticsPage::canAccess(), 403);
    }

    public function mount(): void
    {
        $this->settle($this->looked());
    }

    /** The people of each step, then the list: whichever isn't read yet. */
    public function readNext(): void
    {
        $this->asked++;

        if ($this->looked() === null || ! app(AnalyticsRollupGate::class)->readsMoments()) {
            return;
        }

        foreach (self::WANTED as $what) {
            if (! $this->isUnread($what)) {
                continue;
            }

            try {
                $read = $this->reading($what, count: true);
            } catch (Throwable $failed) {
                // One that can't be read leaves the other as it is.
                report($failed);
                $read = null;
            }

            if ($read === null) {
                $this->failed[] = $what;
            }

            // Kept, the next request finds it; kept by nothing, this one alone shows it, so it reads the rest too.
            if ((int) config('analytics.read_cache_minutes') > 0) {
                return;
            }
        }
    }

    public function tryAgain(): void
    {
        $this->asked++;
        $this->failed = [];
    }

    /** Those who stopped after the step, or those who got to the end. */
    public function show(mixed $end): void
    {
        $this->choose($this->looked()?->of($end === true));
        $this->q = '';
    }

    public function tellApartBy(mixed $by): void
    {
        $this->choose($this->looked()?->toldApartBy($by));
    }

    /** The list narrowed to one value of what the people are told apart by; to the one it is already, no longer by it. */
    public function narrow(mixed $name, mixed $value): void
    {
        $looked = $this->looked();
        $name = is_string($name) ? $name : '';
        $this->choose($looked?->narrowed($name, ($looked->only[$name] ?? null) === $value ? null : $value));
        $this->q = '';
    }

    /** One of the list's own pickers. */
    public function updatedOnly(mixed $value, ?string $name = null): void
    {
        $this->choose($this->looked()?->narrowed((string) $name, $value));
        $this->q = '';
    }

    public function clear(): void
    {
        $this->choose($this->looked()?->everyone());
        $this->q = '';
    }

    public function goToPage(mixed $page): void
    {
        $this->choose($this->looked()?->at($page));
        $this->dispatch('funnel-people-paged');
    }

    public function render(): View
    {
        $counts = $this->counts();
        $looked = $counts === null ? null : $this->looked($counts);

        // Deleted, or changed to what can't be read or has no such step, since the page was drawn.
        if ($counts === null || $looked === null) {
            return view('livewire.admin.funnel-people', ['step' => null]);
        }

        $reads = app(AnalyticsRollupGate::class)->readsMoments();
        $words = new FunnelWords(app(FunnelNamesQuery::class)->of([$counts]));
        $people = $reads ? $this->reading('people') : null;
        $list = $reads ? ($this->reading('crowd')['crowd'] ?? null) : null;
        $report = isset($people['people']) ? new FunnelPeopleReport($people['people'], $counts, $words, $looked->step, $looked->end, (int) config('analytics.row_min_denominator')) : null;
        $q = $this->q();
        $id = JourneyTimeline::read($q);
        $page = $list === null || $q !== '' ? null : max(1, min($looked->page, $list->pages()));
        $rows = match (true) {
            $id !== null && $reads => app(FunnelPeopleQuery::class)->find($counts, $this->readPeriod(), $looked->everyone()->crowd(count($counts->steps)), $id),
            $page !== null => app(FunnelPeopleQuery::class)->page($list, $page),
            default => [],
        };
        $waiting = array_filter(self::WANTED, fn (string $what): bool => $this->isUnread($what));

        return view('livewire.admin.funnel-people', [
            'step' => $looked->step,
            'last' => $looked->step === count($counts->steps),
            'name' => $words->line($counts->steps[$looked->step - 1]),
            'subtitle' => $this->funnel()?->name.' · '.($this->readPeriod()->isCustom() ? $this->readPeriod()->range() : $this->readPeriod()->label()),
            'goal' => (bool) $this->funnel()?->is_goal,
            'looked' => $looked,
            // Which step the list is dated by: in any order, the one the funnel is.
            'dated' => match (true) {
                $counts->order === FunnelOrder::AnyOrder => 'First step',
                $looked->step === 1 && ! $looked->end => 'This step',
                default => 'Last step',
            },
            'reads' => $reads,
            'report' => $report,
            'groups' => $report === null ? [] : $this->groups($report, $looked),
            'days' => $this->days($counts, $looked->only['day'] ?? null),
            'search' => ['q' => $q, 'id' => $id !== null, 'typing' => self::couldBeAnId($q)],
            'rows' => $this->rows($rows),
            'more' => $list !== null && $list->more,
            'paginator' => $page === null || $list->count() === 0 ? null : new LengthAwarePaginator([], $list->count(), FunnelCrowdList::PAGE, $page),
            'failed' => $this->failed,
            'waiting' => $reads ? array_values($waiting) : [],
            'readAt' => isset($people['readAt']) ? $people['readAt']->utc()->format('H:i') : null,
        ]);
    }

    /** Looked at from now on, from a list of its own where it is another one. */
    private function choose(?FunnelPeopleChoice $looked): void
    {
        // Another each time, so a request for figures that was lost is made again by whatever is clicked next.
        $this->asked++;

        if ($looked === null) {
            return;
        }

        if ($looked->at(1)->toArray() !== FunnelPeopleChoice::read($this->choice)?->at(1)->toArray()) {
            $this->failed = array_values(array_diff($this->failed, ['crowd']));
            unset($this->read['crowd']);
        }

        $this->settle($looked);
        $this->at = '';
    }

    private function settle(?FunnelPeopleChoice $looked): void
    {
        $this->choice = $looked?->toArray() ?? [];
        $this->only = array_map(fn (string $name): string => $looked->only[$name] ?? '', self::ONLY);
    }

    private function looked(?FunnelDefinition $counts = null): ?FunnelPeopleChoice
    {
        $counts ??= $this->counts();

        return $counts === null ? null : FunnelPeopleChoice::read($this->choice)?->within(count($counts->steps));
    }

    private function isUnread(string $what): bool
    {
        return ! in_array($what, $this->failed, true) && $this->reading($what) === null;
    }

    /**
     * One of WANTED, as this request read it or as it is kept — or counted
     * now. Kept by this request alone, the drawer is drawn with it even
     * where nothing is kept for longer.
     *
     * @return array{people?: FunnelSplit, crowd?: FunnelCrowdList, readAt: CarbonImmutable}|null
     */
    private function reading(string $what, bool $count = false): ?array
    {
        $counts = $this->counts();
        $looked = $this->looked($counts);

        if ($counts === null || $looked === null) {
            return null;
        }

        $readings = app(FunnelReadings::class);
        $period = $this->readPeriod();
        $crowd = $looked->crowd(count($counts->steps));
        $since = $this->since ??= $readings->refreshed($counts, $period);

        return $this->read[$what] ??= match (true) {
            $what === 'people' => $count ? $readings->people($counts, $period, $since) : $readings->findPeople($counts, $period, $since),
            default => $count ? $readings->crowd($counts, $period, $crowd, $since) : $readings->findCrowd($counts, $period, $crowd, $since),
        };
    }

    /**
     * What the people can be told apart by — where they are of more than one
     * value —, each with its values by name, and the one chosen drawn as
     * bars.
     *
     * @return array{by: string|null, options: array<string, array<string, string>>, rows: list<array<string, mixed>>, others: string|null}
     */
    private function groups(FunnelPeopleReport $report, FunnelPeopleChoice $looked): array
    {
        $options = [];

        foreach (array_keys(FunnelPeopleChoice::BY) as $by) {
            $values = $report->values($by);
            // What the list is narrowed to stays there to be seen, and changed, with nobody left of it.
            $values = isset($looked->only[$by]) && ! in_array($looked->only[$by], $values, true) ? [...$values, $looked->only[$by]] : $values;

            if (count($values) > 1 || isset($looked->only[$by])) {
                $called = app(FunnelNamesQuery::class)->values(AnalyticsDimension::from($by), array_values(array_diff($values, [FunnelCrowd::UNKNOWN])));
                $options[$by] = array_combine($values, array_map(fn (string $value): string => $called[$value]['label'] ?? 'Not recorded', $values));
            }
        }

        $by = isset($options[$looked->by]) ? $looked->by : array_key_first($options);

        return ['by' => $by, 'options' => $options, ...($by === null ? ['rows' => [], 'others' => null] : $report->groups($by, $options[$by] ?? []))];
    }

    /**
     * The days the last step of anybody here can have been on, the latest
     * first — in any order, the first one's, as the funnel is dated by it —,
     * with a day beside the period's at either end: a paid visit is of the
     * day it was where its source is. The one chosen stays, were it none of
     * them.
     *
     * @return array<string, string>
     */
    private function days(FunnelDefinition $counts, ?string $chosen): array
    {
        $period = $this->readPeriod();
        $more = 1 + ($counts->order === FunnelOrder::AnyOrder ? 0 : ($counts->window->days() ?? 1));
        $first = CarbonImmutable::parse($period->fromDay, 'UTC')->subDay();
        $days = [];

        for ($day = CarbonImmutable::parse($period->toDay, 'UTC')->addDays($more)->min($period->today); $day->greaterThanOrEqualTo($first); $day = $day->subDay()) {
            $days[$day->toDateString()] = self::when($day, 'j M');
        }

        return $chosen === null ? $days : $days + [$chosen => self::when(CarbonImmutable::parse($chosen, 'UTC'), 'j M')];
    }

    /**
     * A page of people as it is read: who, where they came from and landed,
     * and when they did the last step.
     *
     * @param  list<Person>  $people
     * @return list<array{journey: string|null, note: string|null, source: string, on: string, landed: string, when: string, after: string|null}>
     */
    private function rows(array $people): array
    {
        $visits = array_filter(array_column($people, 'visit'));
        $sources = app(FunnelNamesQuery::class)->values(AnalyticsDimension::Source, array_values(array_unique(array_filter(array_column($visits, 'source_key'), is_string(...)))));

        return array_map(function (array $person) use ($sources): array {
            $visit = $person['visit'] ?? [];
            $landing = is_string($visit['landing_key'] ?? null) ? $visit['landing_key'] : null;
            $post = $visit['landing_post_id'] ?? null;
            $took = $person['started']->diffInSeconds($person['last']);

            return [
                'journey' => $person['journey'],
                'note' => match (true) {
                    $person['journey'] === null => 'A deleted account',
                    $person['visitor'] !== null && $person['visitor'] !== $person['journey'] => $person['visitor'],
                    default => null,
                },
                'source' => isset($visit['source_key']) ? $sources[$visit['source_key']]['label'] : 'Not recorded',
                'on' => implode(' · ', array_filter([
                    isset($visit['device']) ? TrafficDevice::tryFrom((string) $visit['device'])?->label() : null,
                    isset($visit['country']) ? Countries::name((string) $visit['country']) : null,
                ])),
                'landed' => $landing === null ? 'Not recorded' : LandingRoute::page($landing).($post === null ? '' : ' #'.$post),
                'when' => self::when($person['last'], 'j M, H:i'),
                'after' => $took < 1 ? null : FunnelWords::duration((int) $took).' after the first step',
            ];
        }, $people);
    }

    /** A day or a moment (UTC), with the year where it isn't this one. */
    private static function when(CarbonImmutable $at, string $format): string
    {
        return $at->utc()->format($at->isCurrentYear() ? $format : str_replace('j M', 'j M Y', $format));
    }

    private function q(): string
    {
        return is_string($this->q) ? mb_substr(mb_strtolower(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $this->q))), 0, 80) : '';
    }

    /** Whether what is typed can still become an ID. */
    private static function couldBeAnId(string $q): bool
    {
        return str_starts_with('visitor_', $q) || str_starts_with('user_', $q) || preg_match('/^visitor_[0-9a-f]*$/D', $q) === 1;
    }

    private function funnel(): ?Funnel
    {
        return $this->funnel ??= Funnel::query()->find($this->funnelId);
    }

    private function counts(): ?FunnelDefinition
    {
        try {
            return $this->funnel()?->counts();
        } catch (InvalidFunnelException) {
            return null;
        }
    }

    private function readPeriod(): AnalyticsPeriod
    {
        return $this->days ??= GrowthAnalyticsPage::readPeriod($this->period, $this->from, $this->to);
    }
}
