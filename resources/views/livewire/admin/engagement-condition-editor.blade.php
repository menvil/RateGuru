@php
    /*
     * The condition editor (EngagementConditionEditor): the condition in words
     * first, All or Any where there is more than one row of what must be true,
     * then a row each — a signal, a way of counting, a comparison, a threshold
     * and a period on one line, the details it is narrowed by and what the
     * signal is under it — and the buttons that add a row. About how many
     * members meet it now and how the first row's values spread close it.
     */
    use App\Livewire\Admin\EngagementConditionEditor;

    $positive = collect($rows)->reject(fn (array $row): bool => (bool) $row['not'])->count();
    $bySignal = collect($signals)->flatten(1)->keyBy('value');
@endphp

<div class="rg-admin-condition" data-condition-editor>
    <p class="rg-admin-condition__summary" aria-live="polite">
        @if ($summary !== null)
            <span class="rg-admin-condition__lead">{{ $tasks ? 'Done when:' : 'Earned for:' }}</span> {{ $summary }}
        @else
            <span class="rg-admin-condition__lead">Not complete yet.</span> {{ $errorsByRow[-1] ?? 'Each row says what to change.' }}
        @endif
    </p>

    @if ($positive > 1 && ! $tasks)
        <div class="rg-admin-condition__match">
            <span class="rg-admin-condition__label">Match</span>
            <x-admin.ui.segmented label="Match" compact :value="$condition['match']" :options="['all' => 'All conditions', 'any' => 'Any condition']" wire:model.live="condition.match" />
        </div>
    @endif

    <ol class="rg-admin-condition__rows">
        @foreach ($rows as $index => $row)
            @php
                $signal = $bySignal->get($row['signal']);
                $first = $row['count'] === 'first';
                $share = $row['count'] === 'accuracy';
                $isTierRow = $tierRow === $index;
                $removable = $row['not'] || $positive > 1;
                $path = 'condition.rows.'.$index;
                // A quest's tasks are drawn beside its audience: their controls are named apart.
                $id = 'rg-admin-condition-'.($tasks ? 'task-' : '').$index;
            @endphp
            {{-- Keyed by whether it counts a share too: its threshold's bounds are drawn anew when that changes. --}}
            <li class="rg-admin-condition__row {{ $row['not'] ? 'rg-admin-condition__row--not' : '' }}" wire:key="condition-row-{{ $index }}-{{ $share ? 'share' : 'count' }}">
                <span class="rg-admin-condition__index" aria-hidden="true">{{ $row['not'] ? 'Not' : $index + 1 }}</span>

                <div class="rg-admin-condition__line">
                    <label class="rg-admin-sr-only" for="{{ $id }}-signal">Signal of row {{ $index + 1 }}</label>
                    <select id="{{ $id }}-signal" class="rg-admin-condition__select rg-admin-condition__select--wide" wire:change="pickSignal({{ $index }}, $event.target.value)">
                        @foreach ($signals as $group => $options)
                            <optgroup label="{{ $group }}">
                                @foreach ($options as $option)
                                    <option value="{{ $option['value'] }}" @selected($option['value'] === $row['signal'])>{{ $option['label'] }}{{ $option['waiting'] !== null ? ' · '.mb_strtolower($option['waiting']) : '' }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>

                    <label class="rg-admin-sr-only" for="{{ $id }}-count">Count row {{ $index + 1 }} by</label>
                    <select id="{{ $id }}-count" class="rg-admin-condition__select" wire:change="pickCount({{ $index }}, $event.target.value)">
                        @foreach ($signal['counts'] ?? [] as $value => $label)
                            @continue($isTierRow && $value === 'first')
                            <option value="{{ $value }}" @selected($value === $row['count'])>{{ $label }}</option>
                        @endforeach
                    </select>

                    @if ($first)
                        <span class="rg-admin-condition__fixed">{{ EngagementConditionEditor::firstSays($row) }}</span>
                    @elseif ($isTierRow)
                        {{-- Tiers climb: a member past Silver's threshold is past Bronze's. --}}
                        <span class="rg-admin-condition__fixed">at least each tier’s threshold</span>
                    @else
                        @if ($tasks)
                            {{-- A task is something done: at least once. --}}
                            <span class="rg-admin-condition__fixed">at least</span>
                        @else
                            <label class="rg-admin-sr-only" for="{{ $id }}-op">Comparison of row {{ $index + 1 }}</label>
                            <select id="{{ $id }}-op" class="rg-admin-condition__select rg-admin-condition__select--narrow" wire:model.live="{{ $path }}.op">
                                <option value="gte">at least</option>
                                <option value="eq">exactly</option>
                                <option value="lte">at most</option>
                            </select>
                        @endif

                        <x-admin.ui.number-stepper hide-label :label="'Threshold of row '.($index + 1)" :id="$id.'-value'" :value="$row['value']" :min="$tasks ? 1 : 0" :max="$share ? 100 : 1000000" wire:model.live.debounce.400ms="{{ $path }}.value">
                            @if ($share)
                                <x-slot:unit>%</x-slot:unit>
                            @endif
                        </x-admin.ui.number-stepper>
                    @endif

                    @if ($period === null)
                        <label class="rg-admin-sr-only" for="{{ $id }}-period">Period of row {{ $index + 1 }}</label>
                        <select id="{{ $id }}-period" class="rg-admin-condition__select" wire:change="pickPeriod({{ $index }}, $event.target.value)">
                            @foreach (EngagementConditionEditor::PERIODS as $value => $label)
                                <option value="{{ $value }}" @selected($value === $row['period']['type'])>{{ $label }}</option>
                            @endforeach
                        </select>
                    @endif

                    <x-admin.ui.icon-button variant="ghost" icon="trash-2" :label="'Remove row '.($index + 1)" :disabled="! $removable" wire:click="removeRow({{ $index }})" />
                </div>

                <div class="rg-admin-condition__details">
                    @if ($period !== null)
                        {{-- The screen sets the period: its quest's day, week or season. --}}
                    @elseif (in_array($row['period']['type'], ['rolling', 'signup'], true))
                        <x-admin.ui.number-stepper :label="'Days'" :id="$id.'-days'" :value="$row['period']['days'] ?? null" :min="1" :max="3660" wire:model.live.debounce.400ms="{{ $path }}.period.days" />
                    @elseif ($row['period']['type'] === 'season')
                        <label class="rg-admin-condition__date">From <input type="date" class="rg-admin-condition__select" wire:model.live="{{ $path }}.period.from"></label>
                        <label class="rg-admin-condition__date">to <input type="date" class="rg-admin-condition__select" wire:model.live="{{ $path }}.period.to"></label>
                    @endif

                    @if ($share)
                        <x-admin.ui.number-stepper :label="'Out of at least'" :id="$id.'-sample'" :value="$row['sample']" :min="1" :max="1000000" wire:model.live.debounce.400ms="{{ $path }}.sample">
                            <x-slot:unit>answers</x-slot:unit>
                        </x-admin.ui.number-stepper>
                    @endif

                    @if ($signal['playable'] ?? false)
                        <label class="rg-admin-condition__check">
                            <input type="checkbox" wire:model.live="{{ $path }}.per_play">
                            In one play
                        </label>
                    @endif

                    @foreach ($row['filters'] as $key => $value)
                        <span class="rg-admin-condition__chip">
                            {{ $filterValues[$key]['label'] ?? $key }}: {{ $filterValues[$key]['values'][$value] ?? $value }}
                            <button type="button" aria-label="Remove {{ $filterValues[$key]['label'] ?? $key }} from row {{ $index + 1 }}" wire:click="removeFilter({{ $index }}, @js($key))"><x-admin.ui.icon name="x" :size="14" /></button>
                        </span>
                    @endforeach

                    @php
                        $offered = collect($signal['filters'] ?? [])->filter(fn (string $key): bool => isset($filterValues[$key]));
                    @endphp
                    @if ($offered->isNotEmpty())
                        <label class="rg-admin-sr-only" for="{{ $id }}-filter">Narrow row {{ $index + 1 }} by</label>
                        <select id="{{ $id }}-filter" class="rg-admin-condition__select rg-admin-condition__select--auto" wire:change="addFilter({{ $index }}, $event.target.value); $event.target.value = ''">
                            <option value="">+ Detail</option>
                            @foreach ($offered as $key)
                                <optgroup label="{{ $filterValues[$key]['label'] }}">
                                    @foreach ($filterValues[$key]['values'] as $value => $label)
                                        <option value="{{ $key }}|{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                    @endif
                </div>

                @if ($signal !== null)
                    <p class="rg-admin-condition__hint">
                        {{ $signal['description'] }}
                        @if ($signal['waiting'] !== null)
                            <strong>{{ $signal['waiting'] }}:</strong> a row of it can be saved, and counts nothing until the site records it.
                        @endif
                    </p>
                @endif

                @if (isset($errorsByRow[$index]))
                    <p class="rg-admin-condition__error" role="alert">{{ $errorsByRow[$index] }}</p>
                @endif
            </li>
        @endforeach
    </ol>

    <div class="rg-admin-condition__add">
        <x-admin.ui.button variant="ghost" size="sm" icon="plus" :disabled="count($rows) >= App\Support\Engagement\Conditions\EngagementCondition::MOST_ROWS" wire:click="addRow">{{ $tasks ? 'Add task' : 'Add condition' }}</x-admin.ui.button>
        @unless ($tasks)
            <x-admin.ui.button variant="ghost" size="sm" icon="ban" :disabled="count($rows) >= App\Support\Engagement\Conditions\EngagementCondition::MOST_ROWS" wire:click="addRow(true)">Exclude members who…</x-admin.ui.button>
        @endunless
    </div>

    @if ($members !== null)
        <div class="rg-admin-condition__preview" wire:loading.class="rg-admin-condition__preview--busy">
            @if ($matching !== null)
                <p class="rg-admin-condition__matching">
                    <x-admin.ui.icon name="users" :size="16" />
                    <span>Matches about <strong>{{ number_format($matching) }}</strong> members now</span>
                    <span class="rg-admin-condition__muted">· {{ $members > 0 ? round($matching * 100 / $members, 1) : 0 }}% of {{ number_format($members) }} · each member’s days read as UTC days</span>
                </p>
            @endif

            @if ($histogram !== [])
                <figure class="rg-admin-condition__histogram">
                    <figcaption>How “{{ $histogramRow->describe() }}” spreads among the members who have any</figcaption>
                    @php
                        $most = max(array_column($histogram, 'members')) ?: 1;
                    @endphp
                    <dl>
                        @foreach ($histogram as $step)
                            <div class="rg-admin-condition__bar">
                                <dt>{{ $step['label'] }}</dt>
                                <dd><span style="inline-size: {{ round($step['members'] * 100 / $most, 1) }}%"></span>{{ number_format($step['members']) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </figure>
            @endif
        </div>
    @endif
</div>
