<?php

namespace App\Filament\Resources\Games\Pages;

use App\Actions\Games\ChangeGameFlowAction;
use App\Actions\Games\SaveGameFlowAction;
use App\Contracts\Games\FlowGoal;
use App\Data\Games\GameFlowDraft;
use App\Enums\GameAdvanceMode;
use App\Enums\GameAudience;
use App\Enums\GameDuelGate;
use App\Enums\GameDuelGateMode;
use App\Enums\GameFlowGoal;
use App\Enums\GameFlowStepType;
use App\Enums\GameOnward;
use App\Enums\GamePageDestination;
use App\Enums\GamePostTarget;
use App\Enums\GameResultOffer;
use App\Enums\GameSignupMode;
use App\Enums\GameStepAudience;
use App\Enums\GameVersionStatus;
use App\Exceptions\Games\CannotManageGameException;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Filament\Resources\Games\Concerns\InteractsWithGameEditor;
use App\Filament\Resources\Games\Concerns\PicksPosts;
use App\Filament\Resources\Games\GameResource;
use App\Models\Category;
use App\Models\Game;
use App\Models\GameContentSet;
use App\Models\GameFlow;
use App\Models\GameVersion;
use App\Models\Post;
use App\Models\User;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Queries\Games\FlowGoalsQuery;
use App\Queries\Games\GameDuelSetsQuery;
use App\Queries\Games\GameFlowFactsQuery;
use App\Queries\Games\GamePostPickerQuery;
use App\Queries\Games\GameUnpublishedChangesQuery;
use App\Queries\Traffic\GameWorthQuery;
use App\Services\Games\GamePreviewDrafts;
use App\Support\Analytics\Funnels\FunnelWords;
use App\Support\Games\Flow\DraftFlow;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Flow\FlowGoalRules;
use App\Support\Games\Flow\FlowIssue;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Flow\FlowVisitor;
use App\Support\Games\Flow\GameFlowRunner;
use App\Support\Games\Flow\GameFlowStepSettings;
use App\Support\Games\Flow\GameFlowTemplate;
use App\Support\Games\Flow\GameFlowValidator;
use App\Support\Games\Flow\ListedGoal;
use App\Support\Games\Flow\PostLink;
use App\Support\Media\PostImagePresenter;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Worth\StepLabels;
use App\Support\Traffic\Worth\TrafficStep;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * A game's Flow tab: the screens a visitor moves through around the game, as
 * named flows — made from a template or as a copy, renamed, archived,
 * restored, deleted while no version used them. The flow on screen is one
 * draft until Save — in the top bar, or again at the foot of the selected
 * step's settings (SaveGameFlowAction): steps added where
 * they fit, moved, removed, set and worded. The flow's problems are listed as
 * it stands (GameFlowValidator); a step can be added only where it adds none.
 * The selected step's Preview plays it as a phone shows it, for the visitor
 * chosen, from the flow as it stands: each draw hands the draft to
 * GamePreviewDrafts, and the preview frame plays the steps the stamp names.
 */
final class EditGameFlow extends Page
{
    use InteractsWithGameEditor;
    use PicksPosts;

    protected static string $resource = GameResource::class;

    protected string $view = 'filament.pages.game-flow';

    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    #[Url(as: 'flow', except: 0)]
    public int $flowId = 0;

    #[Url(as: 'step', except: 0)]
    public int $selected = 0;

    #[Locked]
    public int $lockVersion = 1;

    #[Locked]
    public bool $stale = false;

    /** @var array<int, array<string, mixed>> */
    public array $steps = [];

    /** @var array<int, array<string, mixed>> */
    public array $saved = [];

    /** The flow's goal as chosen, by its word (FlowGoal::key()); '' follows the steps (FlowGoalRules::defaultFor). */
    public string $goal = '';

    public string $savedGoal = '';

    /** What was pasted or typed to link a post to the selected step. */
    public string $postLink = '';

    /** @var list<array{id: int, title: string, author: string, votes: int, published: bool}> */
    public array $postMatches = [];

    /** Whether the post picker is open for the selected step. */
    public bool $picking = false;

    public string $postLinkError = '';

    /** Where the step chooser on screen would add a step; null when it is closed. */
    public ?int $insertAt = null;

    public string $flowName = '';

    public string $newFlowTemplate = 'result_first';

    /** What the step panel shows: `settings`, or `preview` — the step played as a phone shows it. */
    public string $panel = 'settings';

    /** Whom the step preview plays the step for: anonymous, known (email left before) or authenticated. */
    public string $previewVisitor = 'anonymous';

    #[Locked]
    public ?string $confirmingFlow = null;

    public function mount(int|string $record): void
    {
        $game = $this->mountGame($record);
        $this->drawFlow($this->chosenFlow($game));
    }

    #[On('discard-game-flow')]
    public function discard(): void
    {
        $game = $this->game();

        if ($game !== null) {
            $this->drawFlow($this->chosenFlow($game));
            $this->resetErrorBag();
        }
    }

    public function reload(): void
    {
        $this->discard();
    }

    #[On('save-game-flow')]
    public function save(): void
    {
        $flow = $this->currentFlow();

        if ($flow === null) {
            $this->toast('This flow no longer exists.', 'error');

            return;
        }

        $this->resetErrorBag();

        try {
            app(SaveGameFlowAction::class)->handle($this->admin(), $flow, new GameFlowDraft(array_values($this->steps), $this->goal !== '' ? $this->goal : null), $this->lockVersion);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());
            $this->toast('Some fields need fixing before the flow can be saved.', 'error');

            return;
        } catch (CannotManageGameException $exception) {
            $this->stale = $exception->isStale();
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        $this->drawFlow($flow->fresh() ?? $flow);
        $this->toast('Flow saved');
    }

    public function selectStep(mixed $index): void
    {
        if (is_numeric($index) && isset($this->steps[(int) $index])) {
            $this->selected = (int) $index;
            $this->insertAt = null;
            $this->resetPostLink();
        }
    }

    /** Adds the step the chosen goal needs, where it fits best. */
    public function addGoalStep(): void
    {
        $goal = $this->chosenGoal();
        $fix = $goal === null ? null : FlowGoalRules::missing((new GameFlowDraft(array_values($this->steps)))->drafts(), $goal)['fix'] ?? null;

        if ($fix !== null) {
            $this->insertStep($fix->value);
        }
    }

    /** Looks the post up as its link or words are typed; an empty field clears what was found. */
    public function updatedPostLink(): void
    {
        if (trim($this->postLink) === '') {
            $this->postMatches = [];
            $this->postLinkError = '';

            return;
        }

        $this->linkPost();
    }

    /**
     * Links the post pasted — its address on this site, #id or id — to the
     * selected step; words look posts up by title or author instead.
     */
    public function linkPost(): void
    {
        $this->postLinkError = '';
        $this->postMatches = [];
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $link = PostLink::parse($this->postLink, $host);

        if ($link->isForeign()) {
            $this->postLinkError = 'No post with that link on '.$host.'. Only posts on this site can be linked.';

            return;
        }

        if ($link->isPost()) {
            $this->choosePost($link->postId);

            return;
        }

        if ($link->words === '') {
            $this->postLinkError = 'Paste a post’s link, its #id, or words from its title.';

            return;
        }

        $this->postMatches = array_values(app(GamePostPickerQuery::class)->linkable($link->words)
            ->map(fn (Post $post): array => [
                'id' => (int) $post->id,
                'title' => (string) $post->title,
                'author' => (string) $post->user?->username,
                'votes' => (int) $post->upvotes_count + (int) $post->downvotes_count,
                'published' => true,
            ])
            ->all());

        if ($this->postMatches === []) {
            $this->postLinkError = 'No post title or author has these words.';
        }
    }

    public function choosePost(mixed $id): void
    {
        $step = $this->steps[$this->selected] ?? null;
        $post = is_numeric($id) ? Post::withTrashed()->find((int) $id) : null;

        if ($step === null || ! array_key_exists('post_target', (array) ($step['settings'] ?? []))) {
            return;
        }

        if ($post === null) {
            $this->postLinkError = 'No post #'.(is_numeric($id) ? (int) $id : '').' on this site.';

            return;
        }

        $this->steps[$this->selected]['settings']['post_id'] = (int) $post->id;
        $this->steps[$this->selected]['settings']['post_target'] = GamePostTarget::Chosen->value;
        $this->resetPostLink();
        $this->toast('Post linked: '.Str::limit((string) $post->title, 60));
    }

    /** Opens the post picker for the selected step, from its first page. */
    public function openPicker(): void
    {
        if (! array_key_exists('post_target', (array) ($this->steps[$this->selected]['settings'] ?? []))) {
            return;
        }

        $this->picking = true;
        $this->pickerSearch = '';
        $this->pickerPage = 1;
    }

    public function closePicker(): void
    {
        $this->picking = false;
    }

    /** The post picked in the picker, linked to the selected step. */
    public function pickPost(mixed $postId): void
    {
        $this->picking = false;
        $this->choosePost($postId);
    }

    public function unlinkPost(): void
    {
        if (isset($this->steps[$this->selected]['settings']['post_id'])) {
            $this->steps[$this->selected]['settings']['post_id'] = null;
        }
    }

    /** Asks, or stops asking, for a rating group on the post the selected step sends the visitor to. */
    public function toggleAsk(mixed $key): void
    {
        $settings = (array) ($this->steps[$this->selected]['settings'] ?? []);
        $type = (string) ($this->steps[$this->selected]['type'] ?? '');

        // Any step that can send to a post asks for groups there — a Full Result saved before it could has no list yet.
        if (! is_string($key) || ! in_array($type, [GameFlowStepType::GoToPost->value, GameFlowStepType::FullResult->value], true)) {
            return;
        }

        $asked = array_values(array_filter(explode(',', (string) ($settings['ask_groups'] ?? ''))));
        $asked = in_array($key, $asked, true) ? array_values(array_diff($asked, [$key])) : [...$asked, $key];
        $this->steps[$this->selected]['settings']['ask_groups'] = implode(',', array_slice($asked, 0, GameFlowStepSettings::MAX_ASK_GROUPS));
    }

    // Duel

    /**
     * A rival added at the top of the selected Duel's ladder: on the first
     * set no rival plays that has Personas, the weakest of its Personas not on
     * the ladder yet — a ladder climbs from the weakest to the boss.
     */
    public function addRung(): void
    {
        $duel = $this->selectedDuel();

        if ($duel === null) {
            return;
        }

        if (count($duel->rungs) >= DuelStepSettings::MOST_RUNGS) {
            $this->toast('A ladder holds at most '.DuelStepSettings::MOST_RUNGS.' rivals.', 'error');

            return;
        }

        // A rival's set is no rival's yet and no rematch's.
        $used = [...array_column($duel->rungs, 'set'), ...$duel->rematchSets];
        $onLadder = array_column($duel->rungs, 'persona');

        foreach ($this->duelSets() as $set) {
            $free = array_values(array_filter($set['personas'], fn (array $persona): bool => ! in_array($persona['id'], $onLadder, true)));

            if ($set['archived'] || in_array($set['id'], $used, true) || $free === []) {
                continue;
            }

            // The set's Personas come weakest first.
            $this->writeRungs([...$duel->rungs, ['persona' => $free[0]['id'], 'set' => $set['id']]]);

            return;
        }

        $this->toast('No content set is free with Personas who answered it. Add Personas to a set in Content → Personas.', 'error');
    }

    /** A rival's set changed: a Persona who hasn't answered the new set gives way to one who has. */
    public function setRungSet(mixed $index, mixed $setId): void
    {
        $duel = $this->selectedDuel();

        if ($duel === null || ! is_numeric($index) || ! isset($duel->rungs[(int) $index]) || ! is_numeric($setId) || (int) $setId <= 0) {
            return;
        }

        $rungs = $duel->rungs;
        $persona = $rungs[(int) $index]['persona'];
        $set = collect($this->duelSets())->firstWhere('id', (int) $setId);
        $answered = array_column($set['personas'] ?? [], 'id');

        if (! in_array($persona, $answered, true) && $answered !== []) {
            $free = array_values(array_diff($answered, array_column($rungs, 'persona')));
            $persona = $free[0] ?? $answered[0];
        }

        $rungs[(int) $index] = ['persona' => $persona, 'set' => (int) $setId];
        $this->writeRungs($rungs);
    }

    public function setRungPersona(mixed $index, mixed $personaId): void
    {
        $duel = $this->selectedDuel();

        if ($duel === null || ! is_numeric($index) || ! isset($duel->rungs[(int) $index]) || ! is_numeric($personaId) || (int) $personaId <= 0) {
            return;
        }

        $rungs = $duel->rungs;
        $rungs[(int) $index] = ['persona' => (int) $personaId, 'set' => $rungs[(int) $index]['set']];
        $this->writeRungs($rungs);
    }

    public function moveRung(mixed $index, mixed $by): void
    {
        $duel = $this->selectedDuel();
        $from = is_numeric($index) ? (int) $index : -1;
        $to = $from + (is_numeric($by) ? (int) $by : 0);

        if ($duel === null || ! isset($duel->rungs[$from], $duel->rungs[$to]) || $from === $to) {
            return;
        }

        $rungs = $duel->rungs;
        [$rungs[$from], $rungs[$to]] = [$rungs[$to], $rungs[$from]];
        $this->writeRungs($rungs);
    }

    public function removeRung(mixed $index): void
    {
        $duel = $this->selectedDuel();

        if ($duel === null || ! is_numeric($index) || ! isset($duel->rungs[(int) $index])) {
            return;
        }

        $rungs = $duel->rungs;
        array_splice($rungs, (int) $index, 1);
        $this->writeRungs($rungs);
    }

    /** A set offered for rematches, or no longer. */
    public function toggleRematchSet(mixed $setId): void
    {
        $duel = $this->selectedDuel();

        if ($duel === null || ! is_numeric($setId) || (int) $setId <= 0) {
            return;
        }

        $sets = in_array((int) $setId, $duel->rematchSets, true) ? array_values(array_diff($duel->rematchSets, [(int) $setId])) : [...$duel->rematchSets, (int) $setId];
        $this->steps[$this->selected]['settings']['rematch_sets'] = implode(',', DuelStepSettings::ids(implode(',', $sets)));
    }

    /** A screen the guest is reminded to save on, or a share button shown, switched. */
    public function toggleDuelChoice(mixed $setting, mixed $name): void
    {
        $duel = $this->selectedDuel();
        $allowed = match ($setting) {
            'save_screens' => DuelStepSettings::SAVE_SCREENS,
            'share_buttons' => DuelStepSettings::SHARE_BUTTONS,
            default => null,
        };

        if ($duel === null || $allowed === null || ! is_string($name) || ! in_array($name, $allowed, true)) {
            return;
        }

        $chosen = $setting === 'save_screens' ? $duel->saveScreens : $duel->shareButtons;
        $chosen = in_array($name, $chosen, true) ? array_values(array_diff($chosen, [$name])) : [...$chosen, $name];
        $this->steps[$this->selected]['settings'][$setting] = implode(',', DuelStepSettings::names(implode(',', $chosen), $allowed));
    }

    /** @var list<array{id: int, name: string, archived: bool, rounds: int, decided: int, personas: list<array{id: int, name: string, matches: int}>}>|null the game's sets as a ladder may use them, read once a request */
    private ?array $duelSets = null;

    /** The selected step's ladder settings, when it is a Duel. */
    private function selectedDuel(): ?DuelStepSettings
    {
        $step = $this->steps[$this->selected] ?? null;

        return $step !== null && ($step['type'] ?? null) === GameFlowStepType::Duel->value ? DuelStepSettings::of((array) ($step['settings'] ?? [])) : null;
    }

    /** @param  list<array{persona: int, set: int}>  $rungs */
    private function writeRungs(array $rungs): void
    {
        $this->steps[$this->selected]['settings']['rungs'] = DuelStepSettings::writeRungs($rungs);
    }

    /**
     * The game's content sets as a ladder may use them (GameDuelSetsQuery).
     *
     * @return list<array{id: int, name: string, archived: bool, rounds: int, decided: int, personas: list<array{id: int, name: string, matches: int}>}>
     */
    private function duelSets(): array
    {
        // Read once a request: an action and the panel drawn after it share it.
        return $this->duelSets ??= app(GameDuelSetsQuery::class)->for($this->gameId);
    }

    /**
     * The Duel panel: its ladder, each rival with its set and its target,
     * the sets free for rematches, and what the editor should know of them.
     *
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    private function duelPanel(array $step): array
    {
        $duel = DuelStepSettings::of((array) ($step['settings'] ?? []));
        $sets = collect($this->duelSets())->keyBy('id');
        $names = User::query()->whereKey(array_column($duel->rungs, 'persona'))->pluck('username', 'id');
        $rungs = [];

        foreach ($duel->rungs as $at => $rung) {
            $set = $sets->get($rung['set']);
            $persona = collect($set['personas'] ?? [])->firstWhere('id', $rung['persona']);
            $rungs[] = [
                'index' => $at,
                'boss' => $at === count($duel->rungs) - 1 && count($duel->rungs) > 1,
                'set' => $rung['set'],
                'persona' => $rung['persona'],
                'name' => $persona['name'] ?? '@'.($names[$rung['persona']] ?? 'unknown'),
                'target' => $persona === null || $set === null ? null : $persona['matches'].' of '.$set['decided'],
                'matches' => $persona['matches'] ?? null,
                // The rival itself is offered even when it no longer answers the set, so the list says what is chosen.
                'personas' => [...($persona === null ? [['id' => $rung['persona'], 'name' => '@'.($names[$rung['persona']] ?? 'unknown'), 'matches' => null]] : []), ...($set['personas'] ?? [])],
            ];
        }

        $targets = array_values(array_filter(array_column($rungs, 'matches'), fn (?int $matches): bool => $matches !== null));
        $sortedTargets = $targets;
        sort($sortedTargets);
        $rungSets = array_column($duel->rungs, 'set');
        // The free sets, and every set ticked whatever it has become since, so a tick the rules refuse can be taken back.
        $rematchSets = $sets->filter(fn (array $set): bool => in_array($set['id'], $duel->rematchSets, true) || (! $set['archived'] && ! in_array($set['id'], $rungSets, true)))->map(fn (array $set): array => [
            'id' => $set['id'],
            'name' => $set['name'].($set['archived'] ? ' (archived)' : (in_array($set['id'], $rungSets, true) ? ' (a rival’s set)' : '')),
            'on' => in_array($set['id'], $duel->rematchSets, true),
            'rivals' => count(array_intersect(array_column($set['personas'], 'id'), array_column($duel->rungs, 'persona'))),
        ])->values()->all();

        foreach (array_diff($duel->rematchSets, $sets->keys()->all()) as $gone) {
            $rematchSets[] = ['id' => $gone, 'name' => 'A set no longer in this game', 'on' => true, 'rivals' => 0];
        }
        $notes = [];

        if (count($targets) > 1 && $targets !== $sortedTargets) {
            $notes[] = 'The targets don’t rise towards the boss. A ladder usually gets harder at each step.';
        }

        if ($duel->rematches > 0) {
            foreach ($rungs as $rung) {
                $covered = $sets->only($duel->rematchSets)->contains(fn (array $set): bool => in_array($rung['persona'], array_column($set['personas'], 'id'), true));

                if (! $covered) {
                    $notes[] = $rung['name'].' has answered no rematch set, so a player who loses to them is offered no rematch.';
                }
            }
        }

        return [
            'rungs' => $rungs,
            'sets' => $sets->reject(fn (array $set): bool => $set['archived'])->values()->all(),
            // A rival's set the list no longer offers — archived, or gone — named as such, so the list says what is chosen.
            'missingSets' => collect($duel->rungs)->pluck('set')->unique()->reject(fn (int $id): bool => $sets->has($id) && ! $sets->get($id)['archived'])->mapWithKeys(fn (int $id): array => [$id => $sets->has($id) ? $sets->get($id)['name'].' (archived)' : 'A set no longer in this game'])->all(),
            'rematchSets' => $rematchSets,
            'notes' => $notes,
            'gates' => array_map(fn (GameDuelGate $gate): array => ['value' => $gate->value, 'label' => $gate->label()], GameDuelGate::cases()),
            'gateModes' => array_map(fn (GameDuelGateMode $mode): array => ['value' => $mode->value, 'label' => $mode->label()], GameDuelGateMode::cases()),
            'saveScreens' => array_map(fn (string $name): array => ['value' => $name, 'label' => ['result' => 'Result', 'ladder' => 'Ladder', 'win' => 'Win', 'lose' => 'Loss'][$name], 'on' => in_array($name, $duel->saveScreens, true)], DuelStepSettings::SAVE_SCREENS),
            'shareButtons' => array_map(fn (string $name): array => ['value' => $name, 'label' => ['share' => 'More', 'link' => 'Link', 'x' => 'X', 'facebook' => 'Facebook', 'whatsapp' => 'WhatsApp', 'telegram' => 'Telegram', 'email' => 'Email'][$name], 'on' => in_array($name, $duel->shareButtons, true)], DuelStepSettings::SHARE_BUTTONS),
            'mostRungs' => DuelStepSettings::MOST_RUNGS,
            'mostRematches' => DuelStepSettings::MOST_REMATCHES,
            'contentUrl' => GameResource::getUrl('content', ['record' => $this->gameId, 'view' => 'personas']),
        ];
    }

    private function resetPostLink(): void
    {
        $this->postLink = '';
        $this->postMatches = [];
        $this->postLinkError = '';
    }

    public function moveStep(mixed $index, mixed $by): void
    {
        $from = is_numeric($index) ? (int) $index : -1;
        $to = $from + (is_numeric($by) ? (int) $by : 0);

        if (isset($this->steps[$from], $this->steps[$to]) && $from !== $to) {
            [$this->steps[$from], $this->steps[$to]] = [$this->steps[$to], $this->steps[$from]];
            $this->selected = $to;
        }
    }

    public function removeStep(mixed $index): void
    {
        if (! is_numeric($index) || ! isset($this->steps[(int) $index]) || $this->steps[(int) $index]['type'] === GameFlowStepType::Game->value) {
            return;
        }

        // The step on screen stays on screen when another one goes.
        $shown = $this->steps[$this->selected]['key'] ?? null;
        array_splice($this->steps, (int) $index, 1);
        $at = array_search($shown, array_column($this->steps, 'key'), true);
        $this->selected = is_int($at) ? $at : max(0, min($this->selected, count($this->steps) - 1));
    }

    /** The selected Game step's delay before the next pair, half a second shorter or longer, within its limits. */
    public function nudgeDelay(mixed $by): void
    {
        $step = $this->steps[$this->selected] ?? null;

        if ($step === null || ($step['type'] ?? null) !== GameFlowStepType::Game->value || ! is_numeric($by)) {
            return;
        }

        $seconds = (float) ($step['settings']['advance_seconds'] ?? 2.5) + ((int) $by <=> 0) * 0.5;
        $this->steps[$this->selected]['settings']['advance_seconds'] = max(GameFlowStepSettings::ADVANCE_SECONDS_MIN, min(GameFlowStepSettings::ADVANCE_SECONDS_MAX, $seconds));
    }

    /**
     * Moves one of what a hidden result offers a guest a place up (-1) or
     * down (1) in the selected Full Result's order.
     */
    public function moveOffer(mixed $offer, mixed $by): void
    {
        $step = $this->steps[$this->selected] ?? null;
        $offer = is_string($offer) ? GameResultOffer::tryFrom($offer) : null;

        if ($step === null || ($step['type'] ?? null) !== GameFlowStepType::FullResult->value || $offer === null || ! is_numeric($by)) {
            return;
        }

        $order = explode(',', (string) GameFlowStepSettings::normalize(GameFlowStepType::FullResult, (array) ($step['settings'] ?? []))['offer_order']);
        $at = array_search($offer->value, $order, true);
        $to = is_int($at) ? $at + ((int) $by <=> 0) : null;

        if ($to === null || $to < 0 || $to >= count($order)) {
            return;
        }

        [$order[$at], $order[$to]] = [$order[$to], $order[$at]];
        $this->steps[$this->selected]['settings']['offer_order'] = implode(',', $order);
    }

    public function openInsert(mixed $position): void
    {
        $this->insertAt = is_numeric($position) ? max(0, min((int) $position, count($this->steps))) : null;
    }

    public function closeInsert(): void
    {
        $this->insertAt = null;
    }

    /**
     * Adds a step of a type at the position given — the chooser names its
     * own — or, from the library, where it fits best: the position the
     * library offered it for, whether or not a chooser is open.
     */
    public function insertStep(mixed $type, mixed $position = null): void
    {
        $type = is_string($type) ? GameFlowStepType::tryFrom($type) : null;
        $drafts = (new GameFlowDraft(array_values($this->steps)))->drafts();
        $position = is_numeric($position) ? (int) $position : ($type !== null ? GameFlowValidator::defaultPosition($drafts, $type) : null);

        if ($type === null || $position === null || ! in_array($type, GameFlowValidator::insertableAt($drafts, $position), true) || count($this->steps) >= SaveGameFlowAction::MOST_STEPS) {
            $this->toast('That step doesn’t fit there.', 'error');

            return;
        }

        array_splice($this->steps, $position, 0, [GameFlowDraft::newStep($type, 'n'.Str::lower(Str::random(10)), $drafts)]);
        $this->selected = $position;
        $this->insertAt = null;
    }

    public function createFlow(mixed $copy = false): void
    {
        $game = $this->game();

        if ($game === null) {
            return;
        }

        $template = GameFlowTemplate::tryFrom($this->newFlowTemplate) ?? GameFlowTemplate::ResultFirst;
        $name = $copy ? $this->flowName.' copy' : $template->label();

        try {
            $flow = app(ChangeGameFlowAction::class)->create($this->admin(), $game, $name, $template, $copy ? $this->flowId : null);
        } catch (CannotManageGameException $exception) {
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        $this->redirect(GameResource::getUrl('flow', ['record' => $game, 'flow' => $flow->id]));
    }

    public function renameFlow(): void
    {
        $flow = $this->currentFlow();

        if ($flow === null) {
            return;
        }

        try {
            $renamed = app(ChangeGameFlowAction::class)->rename($this->admin(), $flow, $this->flowName, $this->lockVersion);
        } catch (CannotManageGameException $exception) {
            // A name refused is not shown as the flow's.
            $this->flowName = $flow->name;
            $this->stale = $exception->isStale();
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        // The name as stored: trimmed, and cut to its limit.
        $this->flowName = (string) $flow->fresh()?->name;

        if ($renamed) {
            // The rename moved the flow on from the version on screen, and nothing else did.
            $this->lockVersion++;
            $this->toast('Flow renamed');
        }
    }

    public function askFlow(mixed $action): void
    {
        $this->confirmingFlow = in_array($action, ['archive', 'delete'], true) ? $action : null;
    }

    public function closeFlow(): void
    {
        $this->confirmingFlow = null;
    }

    /**
     * Archives or deletes the flow on screen, and opens the Flow tab again.
     * The confirm told the page it is leaving, so nothing unsaved asks first;
     * a change refused takes that back.
     */
    public function confirmFlow(): void
    {
        $action = $this->confirmingFlow;
        $this->confirmingFlow = null;
        $flow = $this->currentFlow();
        $game = $this->game();

        if ($flow === null || $game === null || $action === null) {
            $this->js('$store.adminEditor.leaving = false');

            return;
        }

        try {
            $action === 'delete'
                ? app(ChangeGameFlowAction::class)->delete($this->admin(), $flow)
                : app(ChangeGameFlowAction::class)->archive($this->admin(), $flow);
        } catch (CannotManageGameException $exception) {
            $this->js('$store.adminEditor.leaving = false');
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        session()->flash('rg-admin-toast', ['message' => $action === 'delete' ? 'Flow deleted' : 'Flow archived', 'tone' => 'success']);
        $this->redirect(GameResource::getUrl('flow', ['record' => $game]));
    }

    public function restoreFlow(): void
    {
        $flow = $this->currentFlow();

        if ($flow === null) {
            return;
        }

        try {
            app(ChangeGameFlowAction::class)->restore($this->admin(), $flow, $this->lockVersion);
        } catch (CannotManageGameException $exception) {
            $this->stale = $exception->isStale();
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        // Restoring changes no step: what is being edited stays, unsaved edits included.
        $this->lockVersion++;
        $this->toast('Flow restored');
    }

    private function chosenFlow(Game $game): GameFlow
    {
        $flows = GameFlow::query()->where('game_id', $game->id)->orderBy('position')->orderBy('id')->get();
        $flow = $flows->firstWhere('id', $this->flowId) ?? $flows->firstWhere('archived_at', null) ?? $flows->first();
        abort_if($flow === null, 404);

        return $flow;
    }

    private function currentFlow(): ?GameFlow
    {
        return GameFlow::query()->where('game_id', $this->gameId)->find($this->flowId);
    }

    private function drawFlow(GameFlow $flow): void
    {
        $flow->load('steps');
        $draft = GameFlowDraft::of($flow);

        $this->flowId = (int) $flow->id;
        $this->flowName = $flow->name;
        $this->goal = $draft->goal ?? '';
        $this->savedGoal = $this->goal;
        $this->lockVersion = $flow->lock_version;
        $this->stale = false;
        $this->steps = $draft->steps;
        $this->saved = $draft->steps;
        $this->selected = max(0, min($this->selected, count($this->steps) - 1));
        $this->insertAt = null;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $game = $this->game();
        abort_if($game === null, 404);

        $draft = new GameFlowDraft(array_values($this->steps), $this->goal !== '' ? $this->goal : null);
        $drafts = $draft->drafts();
        $chosenGoal = $this->chosenGoal();
        $goal = $chosenGoal ?? FlowGoalRules::defaultFor($drafts);
        $goalStep = FlowGoalRules::stepFor($drafts, $goal);
        $issues = GameFlowValidator::issues($drafts, $chosenGoal, app(GameFlowFactsQuery::class)->for($drafts, $this->gameId));
        $flows = GameFlow::query()->where('game_id', $game->id)->withCount('versions')->with(['steps', 'listedGoal', 'versions' => fn ($query) => $query->orderBy('number')])->orderBy('position')->orderBy('id')->get();
        $flow = $flows->firstWhere('id', $this->flowId);
        $present = array_map(fn ($step): string => $step->type->value, $drafts);
        $step = $this->steps[$this->selected] ?? null;
        $stepType = $step !== null ? GameFlowStepType::tryFrom((string) $step['type']) : null;

        $selectedKey = $step !== null ? DraftFlow::keyOf($step, $this->selected) : null;
        $visitorMode = $this->previewVisitor === 'authenticated' ? 'authenticated' : 'anonymous';
        $flowVisitor = new FlowVisitor($visitorMode === 'authenticated' ? GameAudience::Authenticated : GameAudience::Anonymous, $visitorMode === 'authenticated');
        $selectedDraft = $selectedKey !== null ? GameFlowRunner::find($drafts, (string) $step['key']) : null;
        $setId = (int) GameContentSet::query()->where('game_id', $game->id)->whereNull('archived_at')->orderBy('position')->orderBy('id')->value('id');
        $fullResult = collect($this->steps)->firstWhere('type', GameFlowStepType::FullResult->value);
        $postTitles = Post::withTrashed()->whereKey(collect($this->steps)->pluck('settings.post_id')->filter(fn ($id): bool => is_numeric($id))->map(fn ($id): int => (int) $id)->all())->pluck('title', 'id')->all();
        $gameWorth = app(GameWorthQuery::class);
        $rounds = $gameWorth->rounds($game);
        $mobile = $gameWorth->slice($game, $rounds, device: 'mobile');
        $worth = ['mobile' => $mobile['steps'], 'desktop' => $gameWorth->slice($game, $rounds, device: 'desktop')['steps']];

        return [
            'header' => $this->editorHeader($game, 'flow', ['flow' => $issues !== [] ? (string) count($issues) : null], $this->flowId > 0 ? app(GameUnpublishedChangesQuery::class)->forFlow($game, $this->flowId) : null),
            'flows' => $flows->map(fn (GameFlow $item): array => [
                'id' => (int) $item->id,
                'name' => $item->name,
                'chain' => 'Goal: '.$item->flowGoal()->label().' · '.$item->steps->map(fn ($s) => $s->type->label())->implode(' → '),
                'usage' => $this->flowUsage($item),
                'archived' => $item->isArchived(),
                'url' => GameResource::getUrl('flow', ['record' => $game, 'flow' => $item->id]),
                'current' => (int) $item->id === $this->flowId,
            ])->all(),
            'flowUsage' => $flow === null ? '' : $this->flowUsage($flow),
            'flowLive' => $flow !== null && $flow->versions->contains('status', GameVersionStatus::Active),
            'flowArchived' => $flow?->isArchived() ?? false,
            'flowUsed' => $flow !== null && (int) $flow->versions_count > 0,
            'flowOnly' => $flows->whereNull('archived_at')->count() <= 1,
            'stepPosition' => $step === null ? '' : 'Step '.($this->selected + 1).' of '.count($this->steps).' · '.$this->flowName,
            'stepPreviewUrl' => $selectedKey === null ? null : route('games.preview', [
                'game' => $game->id,
                'set' => $setId,
                'flow' => $this->flowId,
                'start' => 'step:'.$selectedKey,
                'visitor' => $visitorMode,
                'framed' => 1,
                'flow_draft' => app(GamePreviewDrafts::class)->putFlow((int) auth()->id(), $this->flowId, $draft),
            ]),
            'stepSkipped' => $selectedDraft !== null && ! GameFlowRunner::isVisible($selectedDraft, $flowVisitor),
            'stepRequired' => $selectedDraft?->requiredTexts() ?? [],
            'fullPreviewUrl' => GameResource::getUrl('preview', ['record' => $game, 'flow' => $this->flowId, 'start' => $selectedKey !== null ? 'step:'.$selectedKey : 'landing']),
            'templates' => array_map(fn (GameFlowTemplate $template): array => ['value' => $template->value, 'label' => $template->label(), 'description' => $template->description()], GameFlowTemplate::cases()),
            'issues' => $issues,
            'flowIssues' => array_values(array_filter($issues, fn (FlowIssue $issue): bool => $issue->index < 0)),
            'stepIssues' => collect($issues)->filter(fn (FlowIssue $issue): bool => $issue->index >= 0)->groupBy(fn (FlowIssue $issue): int => $issue->index)->map(fn ($group) => $group->pluck('message')->all())->all(),
            'cards' => array_map(fn (array $item, int $index): array => [
                ...$this->card($item, $index, $postTitles),
                'goal' => $index === $goalStep && $goal !== GameFlowGoal::Completed,
                'worth' => $this->worthChip($this->worthRows($item, $rounds, $worth)),
            ], $this->steps, array_keys($this->steps)),
            'stepWorth' => $step === null ? [] : $this->worthRows($step, $rounds, $worth),
            'worthWorkedOut' => $mobile['worked'],
            'worthByGoals' => $mobile['goals'] !== null,
            'valueUrl' => GameResource::getUrl('value', ['record' => $game]),
            'goalCard' => $this->goalCard($drafts, $chosenGoal, $goal, $goalStep, $fullResult),
            'goalSteps' => $goal instanceof ListedGoal ? $this->goalSteps($goal) : null,
            'ratingGroups' => app(RatingConfigurationManager::class)->activeGroups()->map(fn ($group): array => ['key' => (string) $group->key, 'label' => $group->translatedLabel('en')])->values()->all(),
            'categories' => Category::query()->active()->ordered()->get()->mapWithKeys(fn (Category $category): array => [(string) $category->slug => $category->translatedName('en')])->all(),
            'linkedPost' => $this->linkedPost($step),
            'picker' => $this->picking ? [...$this->pickablePosts(), 'title' => 'Choose a post to send visitors to'] : null,
            'feedSorts' => ['' => 'The site’s default', 'newest' => 'Newest', 'top' => 'Top', 'hot' => 'Hot'],
            'library' => array_map(fn (GameFlowStepType $type): array => [
                'type' => $type->value,
                'label' => $type->label(),
                'description' => $type->description(),
                'icon' => $type->icon(),
                'present' => in_array($type->value, $present, true),
                'fits' => GameFlowValidator::defaultPosition($drafts, $type) !== null,
                'tip' => match (true) {
                    in_array($type->value, $present, true) => 'Already in this flow',
                    GameFlowValidator::defaultPosition($drafts, $type) !== null => 'Add '.$type->label(),
                    $type === GameFlowStepType::Registration && self::waitsForSignupStep($fullResult) => 'Sign-up is on Full Result. Set its sign-up to a separate step first.',
                    default => 'Doesn’t fit this flow',
                },
            ], GameFlowStepType::cases()),
            'insertable' => $this->insertAt !== null ? array_map(fn (GameFlowStepType $type): array => ['type' => $type->value, 'label' => $type->label(), 'icon' => $type->icon()], GameFlowValidator::insertableAt($drafts, $this->insertAt)) : [],
            'step' => $step,
            'stepType' => $stepType,
            'stepTexts' => $stepType?->texts() ?? [],
            'duel' => $stepType === GameFlowStepType::Duel ? $this->duelPanel($step) : null,
            'textLimits' => SaveGameFlowAction::TEXT_MAX,
            'audiences' => array_map(fn (GameStepAudience $audience): array => ['value' => $audience->value, 'label' => $audience->label()], GameStepAudience::cases()),
            'signups' => array_map(fn (GameSignupMode $mode): array => ['value' => $mode->value, 'label' => $mode->label()], GameSignupMode::cases()),
            'advances' => [GameAdvanceMode::Auto->value => 'Automatic', GameAdvanceMode::Button->value => 'By button'],
            'delays' => array_map(fn (int $half): float => fdiv($half, 2), range((int) (GameFlowStepSettings::ADVANCE_SECONDS_MIN * 2), (int) (GameFlowStepSettings::ADVANCE_SECONDS_MAX * 2))),
            'nextGames' => Game::query()->whereKeyNot($game->id)->orderBy('title')->get(['id', 'title', 'status'])->map(fn (Game $other): array => ['id' => (int) $other->id, 'title' => $other->title, 'status' => $other->status->label()])->all(),
        ];
    }

    /** The goal chosen in the editor; null while it follows the steps, or once the one chosen is gone. */
    private function chosenGoal(): ?FlowGoal
    {
        $listed = ListedGoal::idIn($this->goal);

        return $listed === null ? GameFlowGoal::tryFrom($this->goal) : app(FlowGoalsQuery::class)->find($this->gameId, $listed);
    }

    /**
     * What a goal of Analytics → Funnels asks for from the start of this game
     * on, step by step, whom it is of where that isn't everyone, and where it
     * is kept.
     *
     * @return array{steps: list<string>, window: string, who: string|null, href: string}
     */
    private function goalSteps(ListedGoal $goal): array
    {
        $words = $goal->asks === null ? null : new FunnelWords(app(FunnelNamesQuery::class)->of([$goal->asks]));

        return [
            'steps' => $words === null ? [] : array_map($words->line(...), $goal->asks->steps),
            'window' => $goal->asks?->window->label() ?? '',
            'who' => $words === null || $goal->asks->audience->isEveryone() ? null : $words->who($goal->asks->audience),
            'href' => GrowthAnalyticsPage::getUrl(['tab' => 'funnels', 'funnel' => (string) $goal->id]),
        ];
    }

    /**
     * The goal card over the canvas: the goals to choose from — those
     * administrators made, those the game counts itself, and those of the whole
     * site —, each with whether this flow reaches it, and what counts for the
     * one in force. The step a goal out of reach needs is offered only where
     * it fits; otherwise the card says what to change first.
     *
     * @param  list<FlowStepDraft>  $drafts
     * @param  array<string, mixed>|null  $fullResult  the flow's Full Result step, as edited
     * @return array<string, mixed>
     */
    private function goalCard(array $drafts, ?FlowGoal $chosen, FlowGoal $goal, ?int $step, ?array $fullResult): array
    {
        $listed = app(FlowGoalsQuery::class)->offered($this->gameId, ListedGoal::idIn($this->goal));
        $choice = function (FlowGoal $option) use ($drafts): array {
            $at = FlowGoalRules::stepFor($drafts, $option);
            $missing = FlowGoalRules::missing($drafts, $option);
            $problem = $option instanceof ListedGoal ? $option->problem : null;

            return [
                'value' => $option->key(),
                'label' => $option->label(),
                'short' => $option instanceof GameFlowGoal ? $option->short() : null,
                'icon' => $option->icon(),
                'status' => match (true) {
                    $problem !== null => 'Can’t be a game’s. '.$problem,
                    $missing !== null => 'Needs '.$missing['needs'],
                    $option instanceof ListedGoal && $at === null => 'Reached on the site',
                    $option instanceof GameFlowGoal && $option->needs() === null => 'Always possible',
                    default => 'In this flow · step '.($at + 1),
                },
                'reachable' => $problem === null && $missing === null,
            ];
        };
        $problem = $goal instanceof ListedGoal ? $goal->problem : null;
        $missing = FlowGoalRules::missing($drafts, $goal);
        $label = $step !== null ? 'step '.($step + 1).' · '.$drafts[$step]->type->label() : '';
        $fix = $missing['fix'] ?? null;
        $fits = $fix !== null && GameFlowValidator::defaultPosition($drafts, $fix) !== null;

        return [
            'groups' => array_values(array_filter([
                ['title' => null, 'choices' => [
                    ['value' => '', 'label' => 'Follow the steps', 'short' => 'Whatever the steps lead to', 'icon' => 'workflow', 'status' => 'Now '.FlowGoalRules::defaultFor($drafts)->label(), 'reachable' => true],
                    ...($listed['archived'] === null ? [] : [[...$choice($listed['archived']), 'short' => 'Archived: offered to no other flow']]),
                ]],
                ['title' => 'Your goals', 'choices' => array_map($choice, $listed['own'])],
                ['title' => 'In the game', 'choices' => array_map($choice, GameFlowGoal::cases())],
                ['title' => 'On the whole site', 'choices' => array_map($choice, $listed['site'])],
            ], fn (array $group): bool => $group['choices'] !== [])),
            'goal' => $goal,
            'chosen' => $chosen !== null,
            'gone' => $chosen === null && $this->goal !== '',
            'reachable' => $problem === null && $missing === null,
            'where' => match (true) {
                $problem !== null => 'This goal can’t be the goal of a game. '.$problem.' Choose another goal.',
                $missing !== null => 'Nothing in this flow can reach this goal. '.($missing['fix'] === null ? 'It needs '.$missing['needs'].'. Choose another goal.' : 'Add '.$missing['needs'].', or choose another goal.'),
                $goal === GameFlowGoal::Completed => 'Counted on the Game step, after the last round.',
                $goal instanceof ListedGoal => '',
                FlowGoalRules::viaSite($drafts, $goal) => 'Reached on the site after '.$label.': voting or commenting there asks for an account, and a sign-up within 7 days counts for this play.',
                $step !== null => 'Counted on '.$label.'.',
                default => '',
            },
            'fix' => $fix !== null && $fits ? ['type' => $fix->value, 'label' => $fix->label()] : null,
            'fixHint' => match (true) {
                $fix === null || $fits => null,
                $fix === GameFlowStepType::Registration && self::waitsForSignupStep($fullResult) => 'Set Full Result’s sign-up to a separate step first, then add '.$fix->label().'.',
                default => $fix->label().' doesn’t fit this flow as it stands.',
            },
        ];
    }

    /**
     * Whether a Registration step waits on Full Result: Full Result goes on
     * to the next step but keeps sign-up on itself or asks for none, so a
     * Registration step fits only once its sign-up is set to a separate step.
     *
     * @param  array<string, mixed>|null  $fullResult
     */
    private static function waitsForSignupStep(?array $fullResult): bool
    {
        return $fullResult !== null
            && ($fullResult['settings']['onward'] ?? GameOnward::Next->value) === GameOnward::Next->value
            && ($fullResult['settings']['signup'] ?? GameSignupMode::Inline->value) !== GameSignupMode::Step->value;
    }

    /**
     * The post the selected step links to, as its panel shows it.
     *
     * @param  array<string, mixed>|null  $step
     * @return array{id: int, title: string, author: string, votes: int, up: int|null, published: bool, url: string}|null
     */
    private function linkedPost(?array $step): ?array
    {
        $id = $step['settings']['post_id'] ?? null;
        $post = is_numeric($id) ? Post::withTrashed()->with(['user:id,username', 'imageAsset.variants'])->find((int) $id) : null;

        if ($post === null) {
            return null;
        }

        $votes = (int) $post->upvotes_count + (int) $post->downvotes_count;

        return [
            'id' => (int) $post->id,
            'title' => (string) $post->title,
            'thumbnail' => app(PostImagePresenter::class)->assetThumbnailUrl($post->imageAsset),
            'author' => (string) ($post->user->username ?? 'someone'),
            'votes' => $votes,
            'up' => $votes > 0 ? (int) round((int) $post->upvotes_count / $votes * 100) : null,
            'published' => ! $post->trashed() && Post::query()->published()->whereKey($post->id)->exists(),
            'url' => route('posts.show', $post->id),
        ];
    }

    /**
     * What reaching a step of the flow is worth, mobile and desktop, every
     * source and country: a row for each step of a visit's worth it lets the
     * visitor reach — the game a row for every round — marked where the value
     * was set by hand.
     *
     * @param  array<string, mixed>  $step
     * @param  array{mobile: array<string, array<string, mixed>>, desktop: array<string, array<string, mixed>>}  $worth
     * @return list<array{step: string, name: string, mobile: string, desktop: string, manual: bool}>
     */
    private function worthRows(array $step, int $rounds, array $worth): array
    {
        $type = GameFlowStepType::tryFrom((string) ($step['type'] ?? ''));

        if ($type === null) {
            return [];
        }

        return array_map(fn (string $key): array => [
            'step' => $key,
            'name' => StepLabels::name($key, $rounds),
            'mobile' => (string) $worth['mobile'][$key]['value'],
            'desktop' => (string) $worth['desktop'][$key]['value'],
            'manual' => $worth['mobile'][$key]['manual'] !== null,
        ], TrafficStep::ofFlowStep($type, (array) ($step['settings'] ?? []), $rounds));
    }

    /**
     * The price on a step's card: its best row — a visitor is worth their
     * best step — “up to” when it has more than one, mobile then desktop
     * when they differ; none while nothing it reaches is worth anything.
     *
     * @param  list<array{step: string, name: string, mobile: string, desktop: string, manual: bool}>  $rows
     * @return array{text: string, tip: string}|null
     */
    private function worthChip(array $rows): ?array
    {
        $mobile = collect($rows)->max(fn (array $row): float => (float) $row['mobile']) ?? 0.0;
        $desktop = collect($rows)->max(fn (array $row): float => (float) $row['desktop']) ?? 0.0;

        if ($mobile <= 0 && $desktop <= 0) {
            return null;
        }

        $pair = fn (string|float $m, string|float $d): string => TrafficMoney::brief($m).(abs((float) $d - (float) $m) > 1e-9 ? ' / '.TrafficMoney::brief($d) : '');

        return [
            'text' => (count($rows) > 1 ? 'up to ' : '').$pair($mobile, $desktop),
            'tip' => 'Worth when reached, mobile / desktop · '.collect($rows)->map(fn (array $row): string => $row['name'].' '.$pair($row['mobile'], $row['desktop']))->implode(' · ').' · worked out from the traffic on the Value tab',
        ];
    }

    /**
     * The post a step sends the visitor to, as its card names it: the linked
     * post's title, a fresh post, or their last pick.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<int, string>  $postTitles
     */
    private function postTarget(array $settings, array $postTitles): string
    {
        return match ($settings['post_target'] ?? '') {
            GamePostTarget::Chosen->value => is_numeric($settings['post_id'] ?? null) && isset($postTitles[(int) $settings['post_id']])
                ? '“'.Str::limit($postTitles[(int) $settings['post_id']], 40).'”'
                : 'a post not linked yet',
            GamePostTarget::Fresh->value => 'a fresh post',
            default => 'their last pick',
        };
    }

    /** A flow's versions: “Used in V1, V3”, “Only in retired V1” or “Not in a version yet”. */
    private function flowUsage(GameFlow $flow): string
    {
        $numbers = fn (GameVersionStatus $status): string => $flow->versions->where('status', $status)->map(fn (GameVersion $version): string => 'V'.$version->number)->implode(', ');
        $active = $numbers(GameVersionStatus::Active);
        $retired = $numbers(GameVersionStatus::Retired);

        return match (true) {
            $flow->isArchived() => 'Archived',
            $active !== '' => 'Used in '.$active,
            $retired !== '' => 'Only in retired '.$retired,
            default => 'Not in a version yet',
        };
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array<int, string>  $postTitles  of the posts the steps link to, by id
     * @return array<string, mixed>
     */
    private function card(array $step, int $index, array $postTitles): array
    {
        $type = GameFlowStepType::tryFrom((string) $step['type']);
        $settings = (array) ($step['settings'] ?? []);
        $texts = (array) ($step['texts'] ?? []);
        $audience = GameStepAudience::tryFrom((string) ($step['audience'] ?? '')) ?? GameStepAudience::All;
        // Every step carries every text column, empty where unused: an empty title falls back to the button.
        $line = trim((string) ($texts['title'] ?? '')) ?: trim((string) ($texts['button_label'] ?? ''));

        return [
            'index' => $index,
            'key' => $step['key'],
            'label' => $type?->label() ?? 'Unknown step',
            'icon' => $type?->icon() ?? 'circle',
            'game' => $type === GameFlowStepType::Game,
            'audience' => $audience === GameStepAudience::All ? null : ($audience === GameStepAudience::Anonymous ? 'Anonymous only' : 'Logged-in only'),
            'summary' => match ($type) {
                GameFlowStepType::Game => ($settings['advance'] ?? 'auto') === 'auto' ? 'Next pair after '.($settings['advance_seconds'] ?? 2.5).' s' : 'Next pair by button',
                GameFlowStepType::EmailCapture => ($settings['required'] ?? false) ? 'Required to continue' : 'Optional · '.($texts['secondary_label'] ?? 'Skip'),
                GameFlowStepType::ResultPreview => ($settings['ask_signup'] ?? false)
                    ? 'Sign-up before the result · '.(($settings['not_now'] ?? true) ? 'Not now link' : 'no Not now')
                    : ($line !== '' ? '“'.Str::limit($line, 60).'”' : $type->description()),
                // The card shows the score and the profile whenever it is drawn; hidden from guests, the lock may show them before sign-up.
                GameFlowStepType::FullResult => (($settings['guest_result'] ?? 'shown') === 'hidden' ? 'Hidden from guests until sign-up'.self::lockTeaser($settings).' · ' : '').match ($settings['onward'] ?? GameOnward::Next->value) {
                    GameOnward::Post->value => (($settings['share_enabled'] ?? true) ? 'Share · ' : '').'Go to a post: '.$this->postTarget($settings, $postTitles).(($settings['auto_open'] ?? false) ? ', opens by itself' : ''),
                    GameOnward::Feed->value => (($settings['share_enabled'] ?? true) ? 'Share · ' : '').'Go to the feed',
                    GameOnward::Page->value => (($settings['share_enabled'] ?? true) ? 'Share · ' : '').'Go to a page: '.self::pageTarget($settings),
                    default => (($settings['share_enabled'] ?? true) ? 'Share · ' : '').(GameSignupMode::tryFrom((string) ($settings['signup'] ?? 'inline')) ?? GameSignupMode::Inline)->label(),
                },
                GameFlowStepType::Feed => trim((string) ($texts['button_label'] ?? '')).' → '.mb_strtolower(['newest' => 'Newest', 'top' => 'Top', 'hot' => 'Hot'][$settings['feed_sort'] ?? ''] ?? 'the feed'),
                GameFlowStepType::GoToPost => trim((string) ($texts['button_label'] ?? '')).' → '.$this->postTarget($settings, $postTitles).(($settings['auto_open'] ?? false) ? ' · opens by itself' : ''),
                GameFlowStepType::GoToPage => trim((string) ($texts['button_label'] ?? '')).' → '.self::pageTarget($settings),
                GameFlowStepType::Duel => self::ladderLine($settings),
                default => $line !== '' ? '“'.Str::limit($line, 60).'”' : ($type?->description() ?? ''),
            },
        ];
    }

    /**
     * A Duel's ladder as its card names it: “Ladder · 3 rivals · 1 rematch · account before the boss”.
     *
     * @param  array<string, mixed>  $settings
     */
    private static function ladderLine(array $settings): string
    {
        $duel = DuelStepSettings::of($settings);
        $rivals = count($duel->rungs);

        return implode(' · ', array_filter([
            'Ladder',
            $rivals === 0 ? 'no rivals yet' : $rivals.' '.Str::plural('rival', $rivals),
            $duel->rematches === 0 ? 'no rematch' : $duel->rematches.' '.Str::plural('rematch', $duel->rematches),
            $duel->gate === GameDuelGate::Never ? null : 'account '.mb_strtolower($duel->gate->label()),
        ]));
    }

    /**
     * What a hidden result's lock shows before sign-up, for the step's summary: the score, the title, both, or nothing.
     *
     * @param  array<string, mixed>  $settings
     */
    private static function lockTeaser(array $settings): string
    {
        $shown = array_keys(array_filter([
            'the score' => (bool) (array_key_exists('lock_shows_score', $settings) ? $settings['lock_shows_score'] : ($settings['show_score'] ?? true)),
            'the title' => (bool) ($settings['lock_shows_profile'] ?? false),
        ]));

        return $shown === [] ? '' : ', '.implode(' and ', $shown).' before it';
    }

    /**
     * Where a step's page way on leads, as its card names it.
     *
     * @param  array<string, mixed>  $settings
     */
    private static function pageTarget(array $settings): string
    {
        return match ($settings['destination'] ?? '') {
            GamePageDestination::Tag->value => '#'.($settings['tag'] ?? '').' tag',
            GamePageDestination::Page->value => (string) (($settings['path'] ?? '') ?: 'a page'),
            GamePageDestination::Url->value => Str::limit((string) ($settings['url'] ?? ''), 50),
            default => (($settings['category'] ?? '') ?: 'a').' category',
        };
    }
}
