@php
    /*
     * One leaderboard (EngagementBoardPage): the header band with its status
     * and figures; its name and status; what it ranks by and its period and
     * countries; its awards; its running standings and the periods closed. One
     * draft, saved from the top bar; the browser counts the unsaved changes
     * (filament.pages.editor.script). A board switched on shows what it keeps
     * as text, with Duplicate.
     */
    use App\Models\EngagementBoard;

    $tones = ['active' => 'success', 'draft' => 'neutral', 'archived' => 'outline'];
    $columns = '--rg-admin-table-columns: 80px minmax(200px, 1fr) 140px; --rg-admin-table-min-width: 460px';
    $closedColumns = '--rg-admin-table-columns: minmax(120px, 1fr) minmax(180px, 1.4fr) 120px 100px; --rg-admin-table-min-width: 560px';
@endphp

<div
    class="rg-admin rg-admin-screen"
    x-data
    x-effect="$store.adminEditor.changes = rgAdminEditorListChanges($wire.data, $wire.saved)"
    x-on:beforeunload.window="if (rgAdminEditorListChanges($wire.data, $wire.saved) > 0) { $event.preventDefault(); $event.returnValue = '' }"
>
    @include('filament.pages.editor.script')

    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-board-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-board-title" class="rg-admin-page-header__title">
                {{ $saved['name'] }}
                <x-admin.ui.badge :tone="$tones[$saved['status']] ?? 'neutral'">{{ ucfirst($saved['status']) }}</x-admin.ui.badge>
            </h1>
            <p class="rg-admin-page-header__description">
                {{ $summary }}
                @if ($publicUrl !== null)
                    · <a href="{{ $publicUrl }}" class="rg-admin-link" target="_blank" rel="noopener">Its page on the site</a>
                @endif
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Members playing now</dt>
                <dd class="rg-admin-stat__value">{{ $standings === null ? '—' : number_format($standings['members']) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Periods closed</dt>
                <dd class="rg-admin-stat__value">{{ number_format(count($closed)) }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        @error('data')
            <x-admin.ui.inline-notice tone="warning">{{ $message }}</x-admin.ui.inline-notice>
        @enderror

        @if ($locked)
            <x-admin.ui.inline-notice tone="info">
                This board is switched on, so its game, measure, period and countries stay as its scores were made of them. Its name, awards and status still change. To change the rest, duplicate it into a new draft.
                <x-slot:actions>
                    <x-admin.ui.button size="sm" icon="copy" wire:click="duplicate">Duplicate</x-admin.ui.button>
                </x-slot:actions>
            </x-admin.ui.inline-notice>
        @endif

        <div class="rg-admin-engagement-levels__cards">
            <x-admin.ui.card title="Leaderboard" description="The English reference text. Other languages are Translation Center’s.">
                <div class="rg-admin-engagement-medal__fields">
                    <x-admin.ui.text-field label="Name" id="rg-admin-engagement-board-name" :value="$data['name']" hint="Over its standings on the site. 60 characters at most." maxlength="60" wire:model="data.name" />
                    <div class="rg-admin-field">
                        <div class="rg-admin-field__head"><span class="rg-admin-label">Status</span></div>
                        <x-admin.ui.segmented label="Status" :value="$data['status']" :options="$locked ? ['active' => 'Active', 'archived' => 'Archived'] : ['draft' => 'Draft', 'active' => 'Active', 'archived' => 'Archived']" wire:model.live="data.status" />
                        <p class="rg-admin-hint">Active: members are ranked, and its periods close. Archived: no longer ranked; its closed periods stay.</p>
                    </div>
                    <x-admin.ui.number-stepper label="Personas" id="rg-admin-engagement-board-personas" :value="$data['personas_until']" :min="0" :max="10000" hint="A period starts full of Personas, scored from their Duel targets and playing at their habits' pace; members push them down as they play. They leave once this many members play the period. 0: never." wire:model.live.debounce.400ms="data.personas_until">
                        <x-slot:unit>{{ (int) $data['personas_until'] === 0 ? 'never' : 'until this many members play' }}</x-slot:unit>
                    </x-admin.ui.number-stepper>
                </div>
                <x-slot:footer class="rg-admin-settings__translations">
                    <x-admin.ui.icon name="languages" :size="16" />
                    <span class="rg-admin-settings__translations-text">{{ $translations['text'] }}</span>
                    @if ($translations['href'] !== null)
                        <a href="{{ $translations['href'] }}" class="rg-admin-link rg-admin-link--arrow">Translate <x-admin.ui.icon name="arrow-right" :size="14" /></a>
                    @else
                        <span class="rg-admin-hint">Translation Center lists it once it is active and members see Engagement.</span>
                    @endif
                </x-slot:footer>
            </x-admin.ui.card>

            <x-admin.ui.card title="What it ranks">
                <fieldset class="rg-admin-engagement-medal__fieldset rg-admin-engagement-medal__fields" @disabled($locked)>
                    <div class="rg-admin-field">
                        <label class="rg-admin-label" for="rg-admin-engagement-board-game">Game</label>
                        <select id="rg-admin-engagement-board-game" class="rg-admin-condition__select" wire:model.live="data.game">
                            <option value="">All games</option>
                            @foreach ($games as $id => $game)
                                <option value="{{ $id }}">{{ $game }}</option>
                            @endforeach
                        </select>
                    </div>
                    <x-admin.ui.segmented label="Ranks by" :value="$data['measure']" :options="EngagementBoard::MEASURES" wire:model.live="data.measure" />
                    @if ($data['measure'] === EngagementBoard::ACCURACY)
                        <x-admin.ui.number-stepper label="Least rounds" id="rg-admin-engagement-board-rounds" :value="$data['min_rounds']" :min="1" :max="10000" wire:model.live.debounce.400ms="data.min_rounds">
                            <x-slot:unit>rounds in the period before a member is ranked</x-slot:unit>
                        </x-admin.ui.number-stepper>
                    @endif
                    <div class="rg-admin-field">
                        <label class="rg-admin-label" for="rg-admin-engagement-board-period">Period</label>
                        <select id="rg-admin-engagement-board-period" class="rg-admin-condition__select" wire:model.live="data.period">
                            @foreach (EngagementBoard::PERIODS as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <p class="rg-admin-hint">UTC days, the same for everyone. When a period closes, places are fixed and become a signal for medals.</p>
                    </div>
                    @if ($data['period'] === EngagementBoard::SEASON)
                        <div class="rg-admin-quests__dates">
                            <x-admin.ui.text-field type="date" label="From" id="rg-admin-engagement-board-from" :value="$data['starts_on']" wire:model.live="data.starts_on" />
                            <x-admin.ui.text-field type="date" label="To" id="rg-admin-engagement-board-to" :value="$data['ends_on']" wire:model.live="data.ends_on" />
                        </div>
                    @endif
                    <x-admin.ui.text-field label="Countries" id="rg-admin-engagement-board-countries" :value="$data['countries']" hint="Two letters each, separated by commas: DE, FR. Empty for every country." wire:model="data.countries" />
                </fieldset>
            </x-admin.ui.card>
        </div>

        <x-admin.ui.card title="Awards at close" description="Medals given to the first places when a period closes: a medal given once, or each week or month.">
            <ol class="rg-admin-quests__rewards">
                @foreach ($data['awards'] as $index => $award)
                    <li class="rg-admin-quests__reward" wire:key="award-{{ $index }}">
                        <x-admin.ui.number-stepper label="Places 1 to" :id="'rg-admin-board-award-places-'.$index" :value="$award['up_to']" :min="1" :max="10000" wire:model.live.debounce.400ms="data.awards.{{ $index }}.up_to" />
                        <label class="rg-admin-sr-only" for="rg-admin-board-award-medal-{{ $index }}">Medal of award {{ $index + 1 }}</label>
                        <select id="rg-admin-board-award-medal-{{ $index }}" class="rg-admin-condition__select rg-admin-condition__select--auto" wire:model.live="data.awards.{{ $index }}.medal">
                            @foreach ($medals as $key => $name)
                                <option value="{{ $key }}">{{ $name }}</option>
                            @endforeach
                        </select>
                        <x-admin.ui.icon-button variant="ghost" icon="trash-2" :label="'Remove award '.($index + 1)" wire:click="removeAward({{ $index }})" />
                    </li>
                @endforeach
            </ol>
            @if (count($data['awards']) < App\Actions\Engagement\SaveEngagementBoardAction::MOST_AWARDS)
                <x-admin.ui.button variant="ghost" size="sm" icon="plus" wire:click="addAward">Add award</x-admin.ui.button>
            @endif
        </x-admin.ui.card>

        <div class="rg-admin-table">
            <div class="rg-admin-card__header">
                <h2 class="rg-admin-card__title">Standings</h2>
                <p class="rg-admin-card__description">{{ $period === null ? 'Not running now.' : 'The running period, '.$period.': active members, and the Personas filling it.' }}</p>
            </div>
            <div class="rg-admin-table__scroll">
                <div class="rg-admin-table__grid" role="table" aria-label="Standings" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Place</div>
                        <div class="rg-admin-table__cell" role="columnheader">Member</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Score</div>
                    </div>
                    @forelse ($standings['rows'] ?? [] as $row)
                        <div class="rg-admin-table__row" role="row">
                            <div class="rg-admin-table__cell rg-admin-tabular" role="cell">{{ number_format($row['place']) }}</div>
                            <div class="rg-admin-table__cell" role="cell">
                                {{ '@'.$row['user']->username }}
                                @if ($row['user']->role === App\Enums\UserRole::Persona)
                                    <x-admin.ui.badge tone="outline">Persona</x-admin.ui.badge>
                                @endif
                            </div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ $row['score'] }}</div>
                        </div>
                    @empty
                        <div class="rg-admin-table__row" role="row"><div class="rg-admin-table__cell" role="cell">Nobody is ranked yet.</div></div>
                    @endforelse
                </div>
            </div>
        </div>

        @if ($closed !== [])
            <div class="rg-admin-table">
                <div class="rg-admin-card__header">
                    <h2 class="rg-admin-card__title">Closed periods</h2>
                </div>
                <div class="rg-admin-table__scroll">
                    <div class="rg-admin-table__grid" role="table" aria-label="Closed periods" style="{{ $closedColumns }}">
                        <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                            <div class="rg-admin-table__cell" role="columnheader">Period</div>
                            <div class="rg-admin-table__cell" role="columnheader">Winner</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Score</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Members</div>
                        </div>
                        @foreach ($closed as $past)
                            <div class="rg-admin-table__row" role="row">
                                <div class="rg-admin-table__cell rg-admin-tabular" role="cell">{{ $past['period'] }}</div>
                                <div class="rg-admin-table__cell" role="cell">{{ collect($past['winners'])->map(fn ($winner) => '@'.$winner->username)->implode(', ') ?: '—' }}</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ $past['score'] ?? '—' }}</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ number_format($past['members']) }}</div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif
    </div>
</div>
