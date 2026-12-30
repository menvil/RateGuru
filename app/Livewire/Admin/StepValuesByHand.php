<?php

namespace App\Livewire\Admin;

use App\Actions\Traffic\SetTrafficStepValueAction;
use App\Enums\TrafficStepValueMode;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Filament\Pages\TrafficSourcesPage;
use App\Filament\Resources\Games\GameResource;
use App\Models\Game;
use App\Models\TrafficStepValue;
use App\Models\User;
use App\Queries\Traffic\GameWorthQuery;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Worth\StepLabels;
use App\Support\Traffic\Worth\TrafficStep;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Traffic sources → Value: the steps of any game whose worth is set by hand,
 * where each is added, changed and taken off (SetTrafficStepValueAction), one
 * at a time in one form. A step that has a value is changed, never set over.
 * A game's Value tab only shows its own and leads here, with the step to
 * open; the page's address names the one open.
 */
final class StepValuesByHand extends Component
{
    /** “12.started”: the step of a game that is set, or changed, first. */
    #[Locked]
    public string $open = '';

    public bool $editing = false;

    /** The value changed: its game and step stay as they are. None while one is added. */
    #[Locked]
    public ?int $changing = null;

    public mixed $game = '';

    public mixed $step = '';

    public mixed $value = '';

    public mixed $mode = TrafficStepValueMode::Always->value;

    public mixed $note = '';

    /** @var array<int, int> how many rounds each game's steps are laid out for */
    private array $rounds = [];

    /** @var array<int, array<string, array<string, mixed>>> each game's steps as they are worth now */
    private array $worked = [];

    public function boot(): void
    {
        abort_unless(TrafficSourcesPage::canAccess(), 403);
    }

    public function mount(): void
    {
        [$game, $step] = array_pad(explode('.', $this->open, 2), 2, '');
        $found = ctype_digit($game) ? Game::query()->find((int) $game) : null;

        if ($found === null || ! in_array($step, $this->settable($found), true)) {
            // Nothing to open: the address lets go of it.
            $this->open === '' ?: $this->dispatch('step-by-hand-opened', open: '');

            return;
        }

        $set = $this->setOf($found, $step);

        if ($set !== null) {
            $this->change($set->id);

            return;
        }

        $this->reset('changing', 'game', 'step', 'value', 'mode', 'note');
        $this->editing = true;
        $this->game = (string) $found->id;
        $this->step = $step;
        $this->draw();
    }

    /** A field sent as a list, as no form of ours does, is an empty one. */
    public function updated(string $property): void
    {
        $field = Str::before($property, '.');

        if (in_array($field, ['game', 'step', 'value', 'mode', 'note'], true) && ! is_scalar($this->{$field})) {
            $this->reset($field);
        }
    }

    public function add(): void
    {
        $this->reset('changing', 'game', 'step', 'value', 'mode', 'note');
        $this->resetErrorBag();
        $this->editing = true;
        $this->dispatch('step-by-hand-opened', open: '');
    }

    public function change(mixed $id): void
    {
        $set = is_numeric($id) ? TrafficStepValue::query()->find((int) $id) : null;

        if ($set === null) {
            $this->toast('This value was taken off since.', 'error');

            return;
        }

        $this->resetErrorBag();
        $this->editing = true;
        $this->changing = $set->id;
        $this->game = (string) $set->game_id;
        $this->step = $set->step;
        $this->value = (string) (float) $set->value;
        $this->mode = $set->mode->value;
        $this->note = (string) $set->note;
        $this->dispatch('step-by-hand-opened', open: $set->game_id.'.'.$set->step);
    }

    public function cancel(): void
    {
        $this->dispatch('step-by-hand-closed');
        $this->reset('editing', 'changing', 'game', 'step', 'value', 'mode', 'note');
        $this->resetErrorBag();
    }

    public function updatedGame(): void
    {
        $this->reset('step', 'value');
        $this->resetErrorBag();
        $this->dispatch('step-by-hand-opened', open: '');
    }

    public function updatedStep(): void
    {
        $this->resetErrorBag();
        $game = $this->changing === null ? $this->chosen() : null;
        $set = $game === null || ! is_string($this->step) ? null : $this->setOf($game, $this->step);

        if ($set !== null) {
            $this->changeInstead($set);

            return;
        }

        $this->draw();
        $this->dispatch('step-by-hand-opened', open: $game === null || $this->step === '' ? '' : $game->id.'.'.$this->step);
    }

    public function save(SetTrafficStepValueAction $values): void
    {
        $set = $this->changing === null ? null : TrafficStepValue::query()->with('game')->find($this->changing);

        if ($this->changing !== null && $set === null) {
            $this->cancel();
            $this->toast('This value was taken off since.', 'error');

            return;
        }

        $game = $set !== null ? $set->game : $this->chosen();

        if ($game === null) {
            $this->addError('game', 'Choose the game first.');

            return;
        }

        $step = $set->step ?? (is_string($this->step) ? $this->step : '');
        $since = $set === null ? $this->setOf($game, $step) : null;

        if ($since !== null) {
            // Set in another tab, or by somebody else, while this one was typed in.
            $this->changeInstead($since);

            return;
        }

        // Only the dollar sign comes off: anything else that is not an amount is refused, never read as another one.
        $value = trim(Str::chopStart(trim(is_scalar($this->value) ? (string) $this->value : ''), '$'));
        $mode = TrafficStepValueMode::tryFrom(is_string($this->mode) ? $this->mode : '') ?? TrafficStepValueMode::Always;

        try {
            $kept = $values->set($this->admin(), $game, $step, $value, $mode, is_string($this->note) ? $this->note : null, unlessSet: $set === null);
        } catch (CannotManageTrafficException $exception) {
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        if ($set === null && ! $kept->wasRecentlyCreated) {
            // By somebody else at this very moment.
            $this->changeInstead($kept);

            return;
        }

        $this->cancel();
        $this->dispatch('step-value-set');
        $this->toast(StepLabels::name($step, $this->roundsOf($game)).' of '.$game->title.' is set to '.TrafficMoney::fine($value).($mode === TrafficStepValueMode::Thin ? ' while a slice has fewer than 30 accounts' : '').'. Postbacks and fresh traffic use it from now on; finished periods keep their real outcomes.');
    }

    public function remove(SetTrafficStepValueAction $values, mixed $id): void
    {
        $set = is_numeric($id) ? TrafficStepValue::query()->with('game')->find((int) $id) : null;

        if ($set?->game !== null) {
            try {
                $values->clear($this->admin(), $set->game, $set->step);
            } catch (CannotManageTrafficException $exception) {
                $this->toast($exception->getMessage(), 'error');

                return;
            }
        }

        if ($this->changing !== null && $this->changing === $set?->id) {
            $this->cancel();
        }

        $this->dispatch('step-value-set');
        $this->toast('The value is taken off: the step is worked out from the traffic again.');
    }

    public function render(): View
    {
        $sets = TrafficStepValue::query()->with(['game' => fn ($game) => $game->withMax('versions', 'round_count')])->get();
        $rounds = $sets->pluck('game')->filter()->unique('id')->mapWithKeys(fn (Game $game): array => [$game->id => $this->roundsOf($game)])->all();
        $sets = $sets->sortBy(fn (TrafficStepValue $set): array => [
            mb_strtolower((string) $set->game?->title),
            $set->game_id,
            array_search($set->step, TrafficStep::all($rounds[$set->game_id] ?? 1), true),
        ]);
        $setBy = User::query()->whereKey($sets->pluck('set_by_user_id')->unique()->all())->pluck('name', 'id');
        $game = $this->chosen();

        return view('livewire.admin.step-values-by-hand', [
            'rows' => $sets->map(fn (TrafficStepValue $set): array => [
                'id' => $set->id,
                'name' => StepLabels::name($set->step, $rounds[$set->game_id] ?? 1),
                'game' => $set->game?->title,
                'href' => $set->game === null ? null : GameResource::getUrl('value', ['record' => $set->game]),
                'value' => TrafficMoney::fine($set->value),
                'mode' => $set->mode === TrafficStepValueMode::Always ? 'Always' : 'Under 30 accounts',
                'note' => $set->note,
                'by' => implode(' · ', array_filter([$setBy[$set->set_by_user_id] ?? null, $set->updated_at->format('j M Y')])),
            ])->values()->all(),
            'games' => $this->editing && $this->changing === null ? Game::query()->orderBy('title')->orderBy('id')->pluck('title', 'id')->all() : [],
            'steps' => $game === null ? [] : array_combine($steps = $this->settable($game), array_map(fn (string $step): string => StepLabels::name($step, $this->roundsOf($game)), $steps)),
            'of' => $this->changing === null || $game === null ? null : StepLabels::name((string) $this->step, $this->roundsOf($game)).' · '.$game->title,
            'worked' => $game === null || ! is_string($this->step) || $this->step === '' ? null : $this->worked($game),
        ]);
    }

    /** The step chosen has a value: it is that one that is changed, with what was kept with it. */
    private function changeInstead(TrafficStepValue $set): void
    {
        $this->change($set->id);
        $this->toast('This step has a value already: change it here.');
    }

    private function setOf(Game $game, string $step): ?TrafficStepValue
    {
        return TrafficStepValue::query()->where('game_id', $game->id)->where('step', $step)->first();
    }

    private function roundsOf(Game $game): int
    {
        // Read with the list where it was: the longest version, as GameWorthQuery::rounds() takes it.
        return $this->rounds[$game->id] ??= (int) $game->getAttribute('versions_max_round_count') ?: app(GameWorthQuery::class)->rounds($game);
    }

    /** The step chosen as it is worth now, for whoever sets it to start from. */
    private function draw(): void
    {
        $game = $this->chosen();

        if ($game !== null && is_string($this->step) && in_array($this->step, $this->settable($game), true)) {
            $this->value = number_format((float) ($this->worked($game) ?? '0'), 4, '.', '');
        }
    }

    /** What the traffic makes the step worth, every source, device and country. */
    private function worked(Game $game): ?string
    {
        $this->worked[$game->id] ??= app(GameWorthQuery::class)->slice($game, $this->roundsOf($game))['steps'];
        $worked = $this->worked[$game->id][$this->step]['worked'] ?? null;

        return $worked === null ? null : (string) $worked;
    }

    private function chosen(): ?Game
    {
        return is_numeric($this->game) ? Game::query()->find((int) $this->game) : null;
    }

    /** @return list<string> the steps of a game a value can be set for: an account and a sign-in have prices instead */
    private function settable(Game $game): array
    {
        return array_values(array_diff(TrafficStep::all($this->roundsOf($game)), ['account', 'login']));
    }

    private function admin(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function toast(string $message, string $tone = 'success'): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: $tone);
    }
}
