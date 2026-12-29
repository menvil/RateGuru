@php
    use App\Enums\FunnelStepType;
    use App\Support\Analytics\Funnels\FunnelStep;
    use App\Support\Analytics\Funnels\FunnelStepDraft;
    use App\Support\Analytics\Funnels\FunnelWords;

    /*
     * A funnel in the drawer over Analytics → Funnels (FunnelEditor): its
     * name; its steps, each a kind picked and what it is narrowed to, with
     * what it counts or what is wrong with it under it, moved and removed on
     * the right; the order and the time; who enters; whether it is a goal.
     * What it counts stays at the bottom of the drawer as it is built
     * (FunnelPreview). The footer cancels and saves — or, closed with
     * something changed, asks whether to discard it.
     */
    $id = 'rg-admin-funnel';
@endphp

<x-admin.ui.drawer
    :id="$id"
    editor
    asks
    :title="$title"
    :subtitle="$subtitle"
    x-on:dismiss="$wire.leave()"
    data-testid="funnel-editor"
>
    <form id="{{ $id }}-form" class="rg-admin-funnel-editor" wire:submit="save" novalidate>
        @if ($gone)
            <x-admin.ui.inline-notice tone="warning">This funnel was deleted meanwhile, so it can’t be saved.</x-admin.ui.inline-notice>
        @elseif ($stale)
            <x-admin.ui.inline-notice tone="warning" data-testid="funnel-editor-stale">
                Someone changed this funnel after you opened it. Reload to see it as it is now; what you changed here is replaced.
                <x-slot:actions><x-admin.ui.button size="sm" icon="refresh-cw" wire:click="reload">Reload</x-admin.ui.button></x-slot:actions>
            </x-admin.ui.inline-notice>
        @endif

        <x-admin.ui.text-field
            label="Name"
            :id="$id.'-name'"
            placeholder="Ad → post → sign-up"
            maxlength="120"
            autocomplete="off"
            required
            hint="Shown in the list of funnels and goals. No two share a name."
            :value="(string) $this->name"
            :error="$errors->first('name') ?: null"
            wire:model.live.debounce.500ms="name"
        />

        <section class="rg-admin-funnel-editor__section" aria-labelledby="{{ $id }}-steps-title">
            <div class="rg-admin-funnel-editor__head">
                <h3 id="{{ $id }}-steps-title" class="rg-admin-label">Steps</h3>
                <span class="rg-admin-field__tag">{{ count($this->keys) }} of {{ $most }}</span>
            </div>
            {{-- A step moved keeps the focus on the button that moved it, one removed leaves it to the step in its place: on what they are picked with where the button can't be pressed. --}}
            <ol
                class="rg-admin-funnel-editor__steps"
                x-data
                x-on:funnel-step-settled.window="$nextTick(() => {
                    const step = $el.querySelector(`[data-step='${$event.detail.step}']`)
                    ;(step?.querySelector(`[data-does='${$event.detail.button}']:not(:disabled)`) ?? step?.querySelector('select'))?.focus()
                })"
            >
                @foreach ($this->keys as $at => $key)
                    @php
                        $step = $this->steps[$key];
                        $type = FunnelStepType::from($step['type']);
                        $can = FunnelStep::refinements($type);
                        $field = $id.'-'.$key;
                        $path = 'steps.'.$key;
                        $of = 'step '.($at + 1);
                    @endphp
                    <li @class(['rg-admin-funnel-editor__step', 'rg-admin-funnel-editor__step--invalid' => $wrong[$at] !== null]) wire:key="funnel-step-{{ $key }}" data-step="{{ $key }}" data-testid="funnel-step">
                        <span class="rg-admin-funnel-editor__number" aria-hidden="true">{{ $at + 1 }}</span>
                        <div class="rg-admin-funnel-editor__fields">
                            <div class="rg-admin-funnel-editor__picks">
                                <label class="rg-admin-sr-only" for="{{ $field }}-type">What {{ $of }} is</label>
                                <select id="{{ $field }}-type" class="rg-admin-condition__select" wire:model.live="{{ $path }}.type" aria-describedby="{{ $field }}-note" @if ($wrong[$at] !== null) aria-invalid="true" @endif>
                                    @foreach ($types as $group => $kinds)
                                        <optgroup label="{{ $group }}">
                                            @foreach ($kinds as $kind)
                                                <option value="{{ $kind->value }}" @selected($kind === $type)>{{ $kind->label() }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endforeach
                                </select>

                                @if (in_array('from_day', $can, true))
                                    @include('livewire.admin.funnel-editor.select', ['label' => 'When they came back, '.$of, 'name' => 'when', 'options' => FunnelStepDraft::RETURNS])
                                    @if (in_array($step['when'], ['on', 'since', 'between'], true))
                                        <span class="rg-admin-funnel-editor__number-field">
                                            <span>{{ $step['when'] === 'on' ? 'On day' : 'From day' }}</span>
                                            <x-admin.ui.number-stepper hide-label :label="'First day to come back on, '.$of" :id="$field.'-from'" :value="$step['from']" :min="1" :max="90" wire:model.live.debounce.400ms="{{ $path }}.from" />
                                        </span>
                                    @endif
                                    @if (in_array($step['when'], ['within', 'between'], true))
                                        <span class="rg-admin-funnel-editor__number-field">
                                            <span>{{ $step['when'] === 'within' ? 'Within' : 'to day' }}</span>
                                            <x-admin.ui.number-stepper hide-label :label="'Last day to come back on, '.$of" :id="$field.'-to'" :value="$step['to']" :min="1" :max="90" wire:model.live.debounce.400ms="{{ $path }}.to" />
                                            @if ($step['when'] === 'within')<span>days</span>@endif
                                        </span>
                                    @endif
                                @endif

                                @if (in_array('times', $can, true))
                                    @include('livewire.admin.funnel-editor.select', ['label' => 'What kind of vote, '.$of, 'name' => 'kind', 'options' => FunnelStepDraft::VOTES])
                                    @if ($step['kind'] === 'times')
                                        <span class="rg-admin-funnel-editor__number-field">
                                            <span>On</span>
                                            <x-admin.ui.number-stepper hide-label :label="'How many posts, '.$of" :id="$field.'-times'" :value="$step['times']" :min="2" :max="100" wire:model.live.debounce.400ms="{{ $path }}.times" />
                                            <span>posts</span>
                                        </span>
                                    @endif
                                @endif

                                @if (in_array('trigger', $can, true))
                                    @include('livewire.admin.funnel-editor.select', ['label' => 'What opened it, '.$of, 'name' => 'trigger', 'options' => ['' => 'Whatever opened it'] + array_column(array_map(fn ($trigger) => [$trigger->value, $trigger->label()], $triggers), 1, 0)])
                                @endif

                                @if (in_array('medal', $can, true))
                                    @include('livewire.admin.funnel-editor.select', ['label' => 'Which medal, '.$of, 'name' => 'medal', 'options' => ['' => 'Any medal'] + array_map(fn (array $medal): string => $medal['name'], $medals)])
                                    @php($levels = $medals[(int) $step['medal']]['levels'] ?? [])
                                    @if ($levels !== [])
                                        @include('livewire.admin.funnel-editor.select', ['label' => 'Which level, '.$of, 'name' => 'level', 'options' => ['' => 'Any level'] + array_map(fn (string $level): string => $level.' or higher', $levels)])
                                    @endif
                                @endif

                                @if (in_array('days', $can, true))
                                    <span class="rg-admin-funnel-editor__number-field">
                                        <span>At least</span>
                                        <x-admin.ui.number-stepper hide-label :label="'Days in a row, '.$of" :id="$field.'-days'" :value="$step['days']" :min="2" :max="1000" wire:model.live.debounce.400ms="{{ $path }}.days" />
                                        <span>days in a row</span>
                                    </span>
                                @endif

                                @if (in_array('did', $can, true))
                                    @include('livewire.admin.funnel-editor.select', ['label' => 'What was done after the result, '.$of, 'name' => 'did', 'options' => FunnelStepDraft::AFTER_RESULT])
                                @endif

                                @if (in_array('at', $can, true))
                                    <span class="rg-admin-funnel-editor__number-field">
                                        <span>{{ $type === FunnelStepType::DuelReached ? 'Duel' : 'Round' }}</span>
                                        <x-admin.ui.number-stepper hide-label :label="($type === FunnelStepType::DuelReached ? 'Which duel, ' : 'Which round, ').$of" :id="$field.'-at'" :value="$step['at']" :min="1" :max="1000" wire:model.live.debounce.400ms="{{ $path }}.at" />
                                    </span>
                                @endif

                                @if (in_array('won', $can, true))
                                    @include('livewire.admin.funnel-editor.select', ['label' => 'How it ended, '.$of, 'name' => 'won', 'options' => ['' => 'Won or lost', '1' => 'Won']])
                                @endif

                                @if (in_array('game', $can, true))
                                    @include('livewire.admin.funnel-editor.select', ['label' => 'Which game, '.$of, 'name' => 'game', 'options' => ['' => $type === FunnelStepType::FlowStep ? 'Pick a game' : 'Any game'] + $games])
                                    @php($game = $ofGames[(int) $step['game']] ?? null)
                                    @if ($game !== null)
                                        @if (in_array('key', $can, true))
                                            @include('livewire.admin.funnel-editor.select', ['label' => 'Which step of the flow, '.$of, 'name' => 'key', 'options' => ['' => 'Pick a step'] + $game['flowSteps']])
                                        @endif
                                        @include('livewire.admin.funnel-editor.select', ['label' => 'Which version, '.$of, 'name' => 'version', 'options' => ['' => 'Any version'] + $game['versions']])
                                    @endif
                                @endif

                                @if (in_array('post', $can, true) && $step['kind'] !== 'times')
                                    @include('livewire.admin.funnel-editor.post', ['for' => $key, 'post' => $posts[$key], 'label' => 'Which post, '.$of])
                                @endif
                            </div>
                            @if ($wrong[$at] !== null)
                                <p class="rg-admin-error" id="{{ $field }}-note" data-testid="funnel-step-error"><x-admin.ui.icon name="circle-alert" :size="12" />{{ $wrong[$at] }}</p>
                            @elseif ($hints[$at] !== null)
                                <p class="rg-admin-hint" id="{{ $field }}-note">{{ $hints[$at] }}</p>
                            @endif
                        </div>
                        <div class="rg-admin-funnel-editor__moves">
                            <x-admin.ui.icon-button icon="arrow-up" :label="'Move '.$of.' up'" variant="ghost" size="sm" :disabled="$at === 0" wire:click="moveStep('{{ $key }}', -1)" data-does="up" />
                            <x-admin.ui.icon-button icon="arrow-down" :label="'Move '.$of.' down'" variant="ghost" size="sm" :disabled="$at === count($this->keys) - 1" wire:click="moveStep('{{ $key }}', 1)" data-does="down" />
                            <x-admin.ui.icon-button icon="trash-2" :label="'Remove '.$of" variant="ghost" size="sm" :disabled="count($this->keys) <= $fewest" wire:click="removeStep('{{ $key }}')" data-does="remove" />
                        </div>
                    </li>
                @endforeach
            </ol>
            <div class="rg-admin-funnel-editor__add">
                <x-admin.ui.button size="sm" icon="plus" wire:click="addStep" :disabled="count($this->keys) >= $most" data-testid="funnel-step-add">Add step</x-admin.ui.button>
                <p class="rg-admin-hint">{{ count($this->keys) >= $most ? 'Six steps at most. Remove one to add another.' : (count($this->keys) <= $fewest ? 'A funnel has at least two steps and at most six.' : 'Up to six steps.') }}</p>
            </div>
            @if ($problem !== null)
                <p class="rg-admin-error" data-testid="funnel-problem"><x-admin.ui.icon name="circle-alert" :size="12" />{{ $problem }}</p>
            @endif
        </section>

        <section class="rg-admin-funnel-editor__section rg-admin-funnel-editor__pair">
            <div class="rg-admin-field">
                <span class="rg-admin-label">Order</span>
                <x-admin.ui.segmented label="Order" :options="$orders" :value="(string) $this->order" wire:model.live="order" data-testid="funnel-order" />
                <p class="rg-admin-hint">{{ $this->order === 'in_order' ? 'A step counts only after the step before it.' : 'Everyone who did all the steps in time counts, whichever came first.' }}</p>
            </div>
            <div class="rg-admin-field">
                <label class="rg-admin-label" for="{{ $id }}-window">Time for all the steps</label>
                <select id="{{ $id }}-window" class="rg-admin-condition__select" wire:model.live="window" aria-describedby="{{ $id }}-window-hint">
                    @foreach ($windows as $window)
                        <option value="{{ $window->value }}" @selected($window->value === $this->window)>{{ $window->label() }}</option>
                    @endforeach
                </select>
                <p class="rg-admin-hint" id="{{ $id }}-window-hint">{{ $windowHint }}</p>
            </div>
        </section>

        <section class="rg-admin-funnel-editor__section" aria-labelledby="{{ $id }}-who-title">
            <div>
                <h3 id="{{ $id }}-who-title" class="rg-admin-label">Who enters</h3>
                <p class="rg-admin-hint">Of the visit the first step was done on. The steps after it count on any visit of the same person: someone can come from an ad and sign up the next day by typing the address.</p>
            </div>
            <div class="rg-admin-funnel-editor__who">
                @include('livewire.admin.funnel-editor.who', ['label' => 'Traffic', 'name' => 'traffic', 'options' => ['' => 'Paid and unpaid', 'paid' => 'Paid', 'unpaid' => 'Unpaid']])
                @include('livewire.admin.funnel-editor.who', ['label' => 'Source', 'name' => 'source', 'options' => ['' => 'Any source'] + $sources])
                @include('livewire.admin.funnel-editor.who', ['label' => 'Campaign', 'name' => 'campaign', 'options' => ['' => 'Any campaign'] + $campaigns])
                @include('livewire.admin.funnel-editor.who', ['label' => 'Device', 'name' => 'device', 'options' => ['' => 'Any device'] + array_column(array_map(fn ($device) => [$device->value, $device->label()], $devices), 1, 0)])
                @include('livewire.admin.funnel-editor.who', ['label' => 'Country', 'name' => 'country', 'options' => ['' => 'Any country'] + $countries])
                @include('livewire.admin.funnel-editor.who', ['label' => 'Landed on', 'name' => 'landing', 'options' => ['' => 'Any page'] + FunnelWords::LANDINGS])
                @if ($this->audience['landing'] === 'game')
                    @include('livewire.admin.funnel-editor.who', ['label' => 'Game landed on', 'name' => 'landing_id', 'options' => ['' => 'Any game'] + $games])
                @elseif ($this->audience['landing'] === 'post')
                    <div class="rg-admin-field">
                        <span class="rg-admin-label">Post landed on</span>
                        @include('livewire.admin.funnel-editor.post', ['for' => 'landing', 'post' => $posts['landing'], 'label' => 'Post landed on'])
                    </div>
                @endif
                @include('livewire.admin.funnel-editor.who', ['label' => 'Visitors', 'name' => 'new_only', 'options' => ['' => 'Everyone', '1' => 'Only those new to the site']])
            </div>
        </section>

        <section class="rg-admin-funnel-editor__section">
            <x-admin.ui.switch
                layout="row"
                label="Use as a goal"
                :id="$id.'-goal'"
                :checked="(bool) $this->goal"
                on-hint="Its last step is what counts, and the first is where it is counted from."
                off-hint="Off: a funnel for finding where people are lost. On: the same funnel is a goal too."
                wire:model.live="goal"
                data-testid="funnel-goal"
            />
        </section>
    </form>

    @if ($counts !== null)
        <livewire:admin.funnel-preview :counts="$counts" :goal="(bool) $this->goal" :period="$this->period" :from="$this->from" :to="$this->to" lazy="on-load" :key="'funnel-preview-'.md5(serialize([$counts, (bool) $this->goal]))" />
    @else
        <div class="rg-admin-funnel-editor__preview" role="status" wire:key="funnel-preview-waits" data-testid="funnel-preview">
            <x-admin.ui.icon name="circle-alert" :size="16" />
            <span>What it counts is shown once the steps are right.</span>
        </div>
    @endif

    <x-slot:footer>
        @if ($this->leaving)
            <p class="rg-admin-funnel-editor__ask" role="alert"><b>Discard the changes?</b> What you changed in this funnel is not saved.</p>
            <x-admin.ui.button wire:click="stay" x-init="$el.focus()" data-testid="funnel-stay">Keep editing</x-admin.ui.button>
            <x-admin.ui.button variant="danger" wire:click="discard" data-testid="funnel-discard">Discard changes</x-admin.ui.button>
        @else
            <span class="rg-admin-funnel-editor__unsaved" data-testid="funnel-unsaved">@if ($unsaved)<span class="rg-admin-funnel-editor__dot" aria-hidden="true"></span>Unsaved changes @endif</span>
            <x-admin.ui.button x-on:click="dismiss()" data-testid="funnel-cancel">Cancel</x-admin.ui.button>
            <x-admin.ui.button variant="primary" type="submit" :form="$id.'-form'" :disabled="! $canSave" wire:loading.attr="disabled" wire:target="save" data-testid="funnel-save">Save</x-admin.ui.button>
        @endif
    </x-slot:footer>
</x-admin.ui.drawer>
