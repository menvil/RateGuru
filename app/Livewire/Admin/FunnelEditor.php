<?php

namespace App\Livewire\Admin;

use App\Actions\Analytics\SaveFunnelAction;
use App\Enums\AnalyticsDimension;
use App\Enums\AuthTrigger;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStart;
use App\Enums\FunnelStepType;
use App\Enums\FunnelTemplate;
use App\Enums\FunnelWindow;
use App\Enums\TrafficDevice;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Filament\Pages\Analytics\AnalyticsView;
use App\Filament\Pages\Analytics\FunnelChoices;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\EngagementMedal;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\User;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Support\Analytics\AnalyticsFilter;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\AnalyticsSource;
use App\Support\Analytics\CampaignKey;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelName;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Analytics\Funnels\FunnelStepDraft;
use App\Support\Geo\Countries;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A funnel in the drawer over Analytics → Funnels: its name, its two to six
 * steps — each picked from what the site records and narrowed by what its
 * kind can be (FunnelStepDraft) — whether they count in order, how long a
 * person has, who enters, and whether it is a goal. A new one starts blank,
 * from a template or as a copy; one of an administrator's own is edited.
 * What is wrong with a step is said beside it as it is built, and what the
 * funnel counts in the page's period is shown under it by a component of its
 * own (FunnelPreview), so counting never holds up the building.
 *
 * Saved through SaveFunnelAction. The drawer keeps the version it was drawn
 * from: a save after somebody else's is refused and says so, and Reload draws
 * the funnel as it is now. Closing it with something changed asks first.
 * Every request asks again that the viewer may open Analytics.
 *
 * @phpstan-import-type StepDraft from FunnelStepDraft
 *
 * @phpstan-type Audience array{traffic: string, source: string, campaign: string, device: string, country: string, landing: string, landing_id: string, new_only: string}
 */
final class FunnelEditor extends Component
{
    /** @var Audience everyone, whoever they are and wherever from */
    private const array EVERYONE = ['traffic' => '', 'source' => '', 'campaign' => '', 'device' => '', 'country' => '', 'landing' => '', 'landing_id' => '', 'new_only' => ''];

    /** What is asked to be built: `new`, an ID, `copy-{id}`, `from-{template}`, `game-{id}` or `as-{start}`. */
    #[Locked]
    public string $build = 'new';

    #[Locked]
    public string $period = AnalyticsPeriod::DEFAULT;

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    /** The funnel edited; 0 of a new one. */
    #[Locked]
    public int $funnelId = 0;

    #[Locked]
    public int $lockVersion = 0;

    /** What a new one was started from, said under the title. */
    #[Locked]
    public string $origin = '';

    #[Locked]
    public bool $stale = false;

    #[Locked]
    public bool $gone = false;

    /** Whether closing asked first, as something here isn't saved. */
    #[Locked]
    public bool $leaving = false;

    /** The draft as it was drawn: another one has something to lose. */
    #[Locked]
    public string $drawn = '';

    public mixed $name = '';

    public mixed $goal = false;

    /** @var array<string, StepDraft> by a key that stays with each as they are moved, so its controls stay its own */
    public array $steps = [];

    /** @var list<string> the keys of the steps, in their order */
    #[Locked]
    public array $keys = [];

    public mixed $order = FunnelOrder::InOrder->value;

    public mixed $window = FunnelWindow::Week->value;

    /** @var Audience */
    public array $audience = self::EVERYONE;

    /** @var array<string, mixed> what a post is searched for, by the step's key, or `landing` */
    public array $searches = [];

    public function boot(): void
    {
        abort_unless(GrowthAnalyticsPage::canAccess(), 403);
    }

    /** @param  array<string, int|string|bool>  $who  whom one started from another tab is of, as FunnelAudience is saved */
    public function mount(string $build, string $period = AnalyticsPeriod::DEFAULT, string $from = '', string $to = '', array $who = []): void
    {
        [$this->build, $this->period, $this->from, $this->to] = [$build, $period, $from, $to];

        match (true) {
            str_starts_with($build, 'from-') => $this->startFrom(FunnelTemplate::from(substr($build, 5))),
            str_starts_with($build, 'as-') => $this->startAs(FunnelStart::from(substr($build, 3)), FunnelAudience::fromArray($who)),
            str_starts_with($build, 'game-') => $this->startWith(Game::query()->findOrFail((int) substr($build, 5))),
            str_starts_with($build, 'copy-') => $this->copy(Funnel::query()->findOrFail((int) substr($build, 5))),
            $build === 'new' => $this->start(),
            default => $this->draw(Funnel::query()->whereNull('built_in')->findOrFail((int) $build)),
        };
    }

    /** Whatever the browser sent is read as the controls can hold it; a change clears what was said of it when it was saved, and what no longer goes with it. */
    public function updated(string $property): void
    {
        $this->leaving = false;
        $this->steps = array_combine($this->keys, array_map(fn (string $key): array => FunnelStepDraft::tidy($this->steps[$key] ?? null), $this->keys));
        $this->audience = self::tidyAudience($this->audience);
        $this->order = (is_string($this->order) ? FunnelOrder::tryFrom($this->order) : null)->value ?? FunnelOrder::InOrder->value;
        $this->window = (is_string($this->window) ? FunnelWindow::tryFrom($this->window) : null)->value ?? FunnelWindow::Week->value;
        $this->name = is_string($this->name) ? $this->name : '';

        if (preg_match('/^steps\.([\w-]+)\.(\w+)$/D', $property, $changed) === 1 && isset($this->steps[$changed[1]])) {
            $this->settleStep($changed[1], $changed[2]);
        }

        if (str_starts_with($property, 'audience.')) {
            $this->settleAudience(substr($property, 9));
        }

        // A step's error may be about its place among the others.
        $this->resetErrorBag(str_starts_with($property, 'name') ? 'name' : ['definition', ...array_map(fn (int $at): string => 'steps.'.$at, array_keys($this->keys))]);
    }

    public function addStep(): void
    {
        if (count($this->steps) < FunnelDefinition::MOST_STEPS) {
            $this->push(FunnelStepDraft::blank(FunnelStepType::SignedUp));
            $this->changed();
        }
    }

    public function removeStep(mixed $key): void
    {
        $at = array_search($key, $this->keys, true);

        if (is_int($at) && count($this->steps) > FunnelDefinition::FEWEST_STEPS) {
            unset($this->steps[$this->keys[$at]], $this->searches[$this->keys[$at]]);
            array_splice($this->keys, $at, 1);
            $this->changed();
            // The button pressed is gone with its step: the step now in its place takes the focus.
            $this->dispatch('funnel-step-settled', step: $this->keys[min($at, count($this->keys) - 1)], button: 'remove');
        }
    }

    /** One place up (−1) or down (1). */
    public function moveStep(mixed $key, mixed $by): void
    {
        $at = array_search($key, $this->keys, true);
        $to = is_int($at) && in_array($by, [-1, 1], true) ? $at + $by : -1;

        if (is_int($at) && isset($this->keys[$to])) {
            [$this->keys[$at], $this->keys[$to]] = [$this->keys[$to], $this->keys[$at]];
            $this->changed();
            $this->dispatch('funnel-step-settled', step: $key, button: $by === -1 ? 'up' : 'down');
        }
    }

    /** A post found for a step, by its key, or for the landing; none to take the one picked off. */
    public function pickPost(mixed $for, mixed $post = null): void
    {
        $picked = is_int($post) && $post > 0 ? (string) $post : '';
        $at = array_search($for, $this->keys, true);

        if (is_int($at)) {
            $this->steps[$this->keys[$at]]['post'] = $picked;
            unset($this->searches[$this->keys[$at]]);
        } elseif ($for === 'landing') {
            $this->audience['landing_id'] = $picked;
            unset($this->searches['landing']);
        }

        $this->changed();
    }

    public function save(): void
    {
        if ($this->gone || $this->stale) {
            return;
        }

        try {
            $funnel = app(SaveFunnelAction::class)->handle(
                $this->admin(),
                $this->funnelId === 0 ? null : $this->funnelId,
                ['name' => $this->name, 'definition' => $this->definition(), 'is_goal' => (bool) $this->goal],
                $this->funnelId === 0 ? null : $this->lockVersion,
            );
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());

            return;
        } catch (CannotManageTrafficException $exception) {
            $this->stale = $exception->isStale();
            $this->gone = $exception->isGone();
            $this->dispatch('rg-admin-toast', message: $exception->getMessage(), tone: 'error');

            return;
        }

        $this->dispatch('funnel-saved', message: '“'.$funnel->name.'” saved', id: $funnel->id);
    }

    /** The funnel as it is now, what was typed here replaced. */
    public function reload(): void
    {
        $funnel = Funnel::query()->find($this->funnelId);

        if ($funnel === null) {
            $this->gone = true;

            return;
        }

        $this->draw($funnel);
        $this->stale = false;
        $this->changed();
    }

    /** Cancel, Escape or the scrim: closed, or asked about first when something here would be lost. */
    public function leave(): void
    {
        if ($this->gone || $this->state() === $this->drawn) {
            $this->discard();

            return;
        }

        $this->leaving = true;
    }

    public function stay(): void
    {
        $this->leaving = false;
    }

    public function discard(): void
    {
        $this->dispatch('close-funnel-editor');
    }

    public function render(): View
    {
        $choices = app(FunnelChoices::class);
        [$counts, $problem] = $this->counts();
        $named = fn (string $field): array => array_values(array_filter(array_column($this->steps, $field)));
        $types = array_column($this->steps, 'type');
        $needs = fn (string $field): bool => array_filter($types, fn (string $type): bool => in_array($field, FunnelStep::refinements(FunnelStepType::from($type)), true)) !== [];
        $games = [...$named('game'), ...($this->audience['landing'] === 'game' ? [$this->audience['landing_id']] : [])];

        return view('livewire.admin.funnel-editor', [
            'title' => ($this->funnelId === 0 ? 'New ' : 'Edit ').($this->goal ? 'goal' : 'funnel'),
            'subtitle' => match (true) {
                $this->funnelId !== 0 => 'A change applies to every period it is opened for',
                $this->origin !== '' => $this->origin,
                default => 'It reads the past at once: every step is recorded all the time',
            },
            'types' => collect(FunnelStepType::cases())->groupBy(fn (FunnelStepType $type): string => $type->group()),
            'hints' => array_map($this->hint(...), array_keys($this->keys)),
            'wrong' => array_map(fn (int $at): ?string => $this->getErrorBag()->first('steps.'.$at) ?: ($problem !== null && $problem->step === $at ? $problem->getMessage() : null), array_keys($this->keys)),
            'problem' => $this->getErrorBag()->first('definition') ?: ($problem !== null && $problem->step === null ? $problem->getMessage() : null),
            'games' => $needs('game') || $this->audience['landing'] === 'game' ? $choices->games($games) : [],
            'ofGames' => $choices->ofGames($named('game'), $needs('key')),
            'medals' => $needs('medal') ? $choices->medals($named('medal')) : [],
            'posts' => $this->posts($choices),
            'triggers' => AuthTrigger::cases(),
            'orders' => array_column(array_map(fn (FunnelOrder $order): array => [$order->value, $order->label()], FunnelOrder::cases()), 1, 0),
            'windows' => FunnelWindow::cases(),
            'windowHint' => FunnelWindow::from((string) $this->window)->hint(),
            'devices' => TrafficDevice::cases(),
            'countries' => collect(Countries::all())->sort()->all(),
            ...$choices->origins($this->origins(), $this->audience['traffic']),
            'counts' => $problem === null ? $counts?->toArray() : null,
            'unsaved' => $this->state() !== $this->drawn,
            'canSave' => ! $this->stale && ! $this->gone && trim((string) $this->name) !== '' && $problem === null,
            'fewest' => FunnelDefinition::FEWEST_STEPS,
            'most' => FunnelDefinition::MOST_STEPS,
        ]);
    }

    private function start(): void
    {
        $this->fill(['steps' => [], 'keys' => []]);
        $this->push(FunnelStepDraft::blank(FunnelStepType::Landed));
        $this->push(FunnelStepDraft::blank(FunnelStepType::SignedUp));
        $this->audience = [...self::EVERYONE, 'new_only' => '1'];
        $this->drawn = $this->state();
    }

    private function startFrom(FunnelTemplate $template): void
    {
        $medal = EngagementMedal::query()->where('key', FunnelTemplate::REGULAR_MEDAL)->value('id');

        $this->origin = 'Started from the template “'.$template->label().'”';
        $this->fillFrom($template->definition(is_numeric($medal) ? (int) $medal : null), self::freeName($template->label()), $template->isGoal());
    }

    private function startAs(FunnelStart $start, FunnelAudience $who): void
    {
        $counts = $start->definition($who);
        $campaign = $who->campaign === null ? null : app(FunnelNamesQuery::class)->values(AnalyticsDimension::Campaign, [$who->campaign])[$who->campaign]['label'];

        $this->origin = $start->origin($who);
        $this->fillFrom($counts, self::freeName($start->name($campaign)), false);
    }

    /** From a game's own page: from its start to a sign-up, by way of the third round of its latest version — the middle one of a game that short — and the result. */
    private function startWith(Game $game): void
    {
        $in = fn (FunnelStepType $type, array $narrowed = []): FunnelStep => FunnelStep::of($type, ['game' => (int) $game->id, ...$narrowed]);
        $latest = $game->versions()->first();
        $halfway = $latest?->scale()->halfway($latest->round_count);

        $this->origin = 'From the page of “'.$game->internal_name.'”';
        // Cut as a campaign's name is: what it is the start of is still said.
        $this->fillFrom(new FunnelDefinition(array_values(array_filter([
            $in(FunnelStepType::GameStarted),
            $halfway === null ? null : $in(FunnelStepType::RoundReached, ['at' => min(3, $halfway)]),
            $in(FunnelStepType::ResultSeen),
            FunnelStep::of(FunnelStepType::SignedUp),
        ]))), self::freeName(Str::limit($game->internal_name, 99, '…').' → sign-up'), false);
    }

    private function copy(Funnel $funnel): void
    {
        $this->origin = 'A copy of “'.$funnel->name.'”';
        $this->fillFrom($funnel->counts(), self::freeName($funnel->name), $funnel->is_goal);
    }

    private function draw(Funnel $funnel): void
    {
        $this->funnelId = $funnel->id;
        $this->lockVersion = $funnel->lock_version;
        $this->fillFrom($funnel->counts(), $funnel->name, $funnel->is_goal);
    }

    private function fillFrom(FunnelDefinition $counts, string $name, bool $goal): void
    {
        [$this->name, $this->goal, $this->steps, $this->keys, $this->searches] = [$name, $goal, [], [], []];

        foreach ($counts->steps as $step) {
            $this->push(FunnelStepDraft::of($step));
        }

        $this->order = $counts->order->value;
        $this->window = $counts->window->value;
        $this->audience = self::tidyAudience(array_map(fn (int|string|bool $value): string => $value === true ? '1' : (string) $value, $counts->audience->toArray()));
        $this->drawn = $this->state();
    }

    /** @param  StepDraft  $step */
    private function push(array $step): void
    {
        // Never one used before, so a step removed and another added are two.
        $key = 's-'.bin2hex(random_bytes(4));
        $this->keys[] = $key;
        $this->steps[$key] = $step;
    }

    private function changed(): void
    {
        $this->leaving = false;
        $this->resetErrorBag();
    }

    /** What a step's other fields are left at once one of them changed. */
    private function settleStep(string $key, string $field): void
    {
        $step = $this->steps[$key];

        $this->steps[$key] = match ($field) {
            'type' => FunnelStepDraft::retyped($step, FunnelStepType::from($step['type'])),
            // A version, and a step of the flow, are of one game.
            'game' => [...$step, 'version' => '', 'key' => ''],
            'medal' => [...$step, 'level' => ''],
            // Several posts are no one post.
            'kind' => $step['kind'] === 'times' ? [...$step, 'post' => ''] : $step,
            default => $step,
        };
    }

    private function settleAudience(string $field): void
    {
        if ($field === 'landing') {
            $this->audience['landing_id'] = '';
        }

        // A source and a campaign that bring no such traffic go with it.
        if ($field === 'traffic' && ! FunnelChoices::hasSource($this->audience['traffic'], $this->audience['source'])) {
            [$this->audience['source'], $this->audience['campaign']] = ['', ''];
        } elseif ($field === 'traffic' && ! FunnelChoices::hasCampaign($this->audience['traffic'], $this->audience['campaign'])) {
            $this->audience['campaign'] = '';
        }

        if ($field === 'source' && $this->audience['campaign'] !== '' && ! app(AnalyticsView::class)->campaignBelongs($this->origins())) {
            $this->audience['campaign'] = '';
        }
    }

    /** Whose sources and campaigns are offered: the page's period, and the source chosen here. */
    private function origins(): AnalyticsFilter
    {
        return new AnalyticsFilter(GrowthAnalyticsPage::readPeriod($this->period, $this->from, $this->to), null, AnalyticsSource::read($this->audience['source']), CampaignKey::read($this->audience['campaign']));
    }

    /** @return array{steps: list<array<string, string|bool>>, order: mixed, window: mixed, audience: array<string, string>} the draft as FunnelDefinition reads it */
    private function definition(): array
    {
        return [
            'steps' => array_map(fn (string $key): array => FunnelStepDraft::saved($this->steps[$key]), $this->keys),
            'order' => $this->order,
            'window' => $this->window,
            'audience' => array_filter($this->audience, fn (string $value): bool => $value !== ''),
        ];
    }

    /** @return array{0: FunnelDefinition|null, 1: InvalidFunnelException|null} what the draft counts, or why it can't */
    private function counts(): array
    {
        try {
            return [FunnelDefinition::fromArray($this->definition()), null];
        } catch (InvalidFunnelException $invalid) {
            return [null, $invalid];
        }
    }

    private function state(): string
    {
        return hash('xxh128', serialize([trim((string) $this->name), (bool) $this->goal, $this->definition()]));
    }

    /** What the step at a place counts, and what being first or after a landing means for it. */
    private function hint(int $at): ?string
    {
        $type = FunnelStepType::from($this->steps[$this->keys[$at]]['type']);
        $afterPost = $at > 0 && $type === FunnelStepType::PostOpened && $this->steps[$this->keys[0]]['type'] === FunnelStepType::Landed->value && $this->audience['landing'] === 'post';

        return implode(' ', array_filter([
            $at === 0 ? 'Everyone who did this in the period enters, once each.' : null,
            $afterPost ? 'A post opened after the one they landed on.' : null,
            $type->hint(),
        ])) ?: null;
    }

    /**
     * The posts picked and those a search found, by the key of what they are
     * for.
     *
     * @return array<string, array{picked: string|null, search: string, found: array<int, string>|null}>
     */
    private function posts(FunnelChoices $choices): array
    {
        $for = ['landing' => $this->audience['landing'] === 'post' ? $this->audience['landing_id'] : ''];

        foreach ($this->steps as $key => $step) {
            $for[$key] = $step['post'];
        }

        // Named as everywhere a funnel is said in words.
        $names = app(FunnelNamesQuery::class)->posts(array_values(array_map(intval(...), array_filter($for))));

        return array_combine(array_keys($for), array_map(function (string $key, string $picked) use ($choices, $names): array {
            $search = is_string($this->searches[$key] ?? null) ? mb_substr($this->searches[$key], 0, 120) : '';

            return [
                'picked' => $picked === '' ? null : trim('#'.$picked.' '.($names[(int) $picked] ?? '')),
                'search' => $search,
                'found' => trim($search) === '' ? null : $choices->posts($search),
            ];
        }, array_keys($for), $for));
    }

    /**
     * @param  array<array-key, mixed>  $audience
     * @return Audience
     */
    private static function tidyAudience(array $audience): array
    {
        $text = fn (string $name): string => is_string($audience[$name] ?? null) || is_int($audience[$name] ?? null) ? mb_substr((string) $audience[$name], 0, 140) : '';

        return [
            'traffic' => in_array($text('traffic'), [FunnelAudience::PAID, FunnelAudience::UNPAID], true) ? $text('traffic') : '',
            'source' => $text('source'),
            'campaign' => $text('campaign'),
            'device' => $text('device'),
            'country' => $text('country'),
            'landing' => in_array($text('landing'), FunnelAudience::LANDINGS, true) ? $text('landing') : '',
            'landing_id' => $text('landing_id'),
            'new_only' => ($audience['new_only'] ?? '') === true || $text('new_only') === '1' ? '1' : '',
        ];
    }

    /** The name given, or the first free after it. */
    private static function freeName(string $name): string
    {
        return FunnelName::free($name, Funnel::query()->pluck('name'));
    }

    private function admin(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
