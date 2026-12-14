@php
    /*
     * Streaks (EngagementStreaksPage): the header band with its figures, what
     * makes a day count, the freezes and the reminder in flush cards side by
     * side, and the Loyalty medals a streak earns. One draft, saved from the
     * top bar; the browser counts the unsaved changes (filament.pages.editor.script).
     */
    use App\Support\Engagement\StreakSettings;

    $tones = ['active' => 'success', 'draft' => 'neutral', 'archived' => 'outline'];
    $columns = '--rg-admin-table-columns: 90px minmax(200px, 1fr) 100px 120px 104px; --rg-admin-table-min-width: 620px';
@endphp

<div
    class="rg-admin rg-admin-screen"
    x-data
    x-effect="$store.adminEditor.changes = rgAdminEditorChanges($wire.data, $wire.saved)"
    x-on:beforeunload.window="if (rgAdminEditorChanges($wire.data, $wire.saved) > 0) { $event.preventDefault(); $event.returnValue = '' }"
>
    @include('filament.pages.editor.script')

    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-streaks-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-streaks-title" class="rg-admin-page-header__title">Streaks</h1>
            <p class="rg-admin-page-header__description">
                A streak is the days in a row on which a member did at least one counted thing. Active days are counted in total too, so a broken streak never erases what was done.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">On a streak now</dt>
                <dd class="rg-admin-stat__value">{{ number_format($onStreak) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Longest current</dt>
                <dd class="rg-admin-stat__value">{{ number_format($longest) }} days</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Freezes used, 7 days</dt>
                <dd class="rg-admin-stat__value">{{ number_format($frozenThisWeek) }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        {{-- Said as it appears, and tied to the switches it is about, for a screen reader as for the eye. --}}
        @php($actsError = $errors->first('data.acts') ?: null)
        @if ($actsError !== null)
            <x-admin.ui.inline-notice tone="warning" id="rg-admin-streaks-acts-error" role="alert">{{ $actsError }}</x-admin.ui.inline-notice>
        @endif

        <div class="rg-admin-engagement-levels__cards">
            <x-admin.ui.card
                title="An active day"
                description="What makes a day count. A change applies from now on: days already counted stay."
                flush
                role="group"
                aria-label="An active day"
                :aria-describedby="$actsError !== null ? 'rg-admin-streaks-acts-error' : null"
            >
                @foreach (StreakSettings::WORDS as $act => [$label, $hint])
                    <x-admin.ui.switch
                        layout="row"
                        :label="$label"
                        :id="'rg-admin-streaks-act-'.$act"
                        :checked="$data['acts'][$act] ?? false"
                        :on-hint="$hint"
                        :off-hint="$hint"
                        wire:model="data.acts.{{ $act }}"
                    />
                @endforeach
            </x-admin.ui.card>

            <div class="rg-admin-engagement-medal__stack">
                <x-admin.ui.card title="Freezes" description="A freeze keeps a streak over one missed day, used by itself when the member comes back." flush>
                    @include('filament.pages.engagement-streaks.setting', ['key' => 'free_each_week', 'label' => 'Free each week', 'hint' => 'Given every Monday, up to the most a member holds.', 'max' => 7, 'unit' => 'a week'])
                    @include('filament.pages.engagement-streaks.setting', ['key' => 'most_freezes', 'label' => 'Most a member holds', 'hint' => 'Freezes past this are not given.', 'max' => 10, 'unit' => 'at most'])
                    <x-admin.ui.switch
                        layout="row"
                        label="One more for every week in a row"
                        id="rg-admin-streaks-earn"
                        :checked="$data['freeze_every_week_kept']"
                        on-hint="Each 7 days a streak reaches gives a freeze, up to the most a member holds."
                        off-hint="Freezes come only each Monday."
                        wire:model="data.freeze_every_week_kept"
                    />
                </x-admin.ui.card>

                <x-admin.ui.card title="Reminder" description="In the bell, on a day with nothing counted yet, while members see Engagement." flush>
                    <x-admin.ui.switch
                        layout="row"
                        label="Remind before a streak breaks"
                        id="rg-admin-streaks-remind"
                        :checked="$data['remind']"
                        on-hint="Once that evening, to a member whose streak ends at midnight unless they act today."
                        off-hint="No reminder: a streak ends without a word."
                        wire:model.live="data.remind"
                    />
                    <div class="rg-admin-switch-row">
                        <div class="rg-admin-switch-row__text">
                            <div class="rg-admin-switch-row__head"><label class="rg-admin-switch-row__label" for="rg-admin-streaks-at">At</label></div>
                            <p class="rg-admin-switch-row__hint">The member’s own time.</p>
                        </div>
                        <select id="rg-admin-streaks-at" class="rg-admin-condition__select rg-admin-condition__select--auto" wire:model="data.remind_at" @disabled(! $data['remind'])>
                            @foreach (StreakSettings::REMIND_AT as $at)
                                <option value="{{ $at }}">{{ $at }}</option>
                            @endforeach
                        </select>
                    </div>
                </x-admin.ui.card>
            </div>
        </div>

        <div class="rg-admin-table">
            <div class="rg-admin-card__header">
                <h2 class="rg-admin-card__title">Milestones</h2>
                <p class="rg-admin-card__description">Each is a Loyalty medal: a streak reaching its days earns it. Open one to change it.</p>
            </div>
            <div class="rg-admin-table__scroll">
                <div class="rg-admin-table__grid" role="table" aria-label="Streak milestones" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Days</div>
                        <div class="rg-admin-table__cell" role="columnheader">Medal</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">XP</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Members have it</div>
                        <div class="rg-admin-table__cell" role="columnheader">Status</div>
                    </div>
                    @forelse ($milestones as $milestone)
                        <div class="rg-admin-table__row" role="row">
                            <div class="rg-admin-table__cell rg-admin-tabular" role="cell">{{ number_format($milestone['days']) }}</div>
                            <div class="rg-admin-table__cell" role="cell"><a href="{{ $milestone['href'] }}" class="rg-admin-table__name rg-admin-table__name--link">{{ $milestone['name'] }}</a></div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">+{{ number_format($milestone['xp']) }}</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ number_format($milestone['have']) }}</div>
                            <div class="rg-admin-table__cell" role="cell"><x-admin.ui.badge :tone="$tones[$milestone['status']] ?? 'neutral'">{{ ucfirst($milestone['status']) }}</x-admin.ui.badge></div>
                        </div>
                    @empty
                        <div class="rg-admin-table__row" role="row"><div class="rg-admin-table__cell" role="cell">No medal counts a streak yet.</div></div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
