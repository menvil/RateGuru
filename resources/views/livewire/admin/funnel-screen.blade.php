@php
    /*
     * Analytics → Funnels, one funnel (FunnelScreen): how it counts, how many
     * entered and got to the end, and what to look at beside them — the
     * period before, a split of who entered, another funnel —; the steps as
     * bars; then the split, what a person at each step cost, and which ad
     * networks are told of a goal. A figure not read yet is a skeleton in its
     * place.
     */
@endphp

<div class="rg-admin-funnel" x-init="restore($el, '.rg-admin-funnel__title')" data-testid="funnel-screen">
    @if ($funnel === null)
        <x-admin.ui.card>
            <x-admin.ui.empty-state icon="filter" title="This funnel can’t be shown" data-testid="funnel-gone">
                It was deleted, or what it counts can no longer be read.
                <x-slot:action>
                    <x-admin.ui.button size="sm" icon="arrow-left" x-on:click="$dispatch('open-funnel', { id: '' })">All funnels and goals</x-admin.ui.button>
                </x-slot:action>
            </x-admin.ui.empty-state>
        </x-admin.ui.card>
    @else
        <div class="rg-admin-funnel__back">
            {{-- Back on the list, the focus is on the funnel it came from. --}}
            <x-admin.ui.button variant="ghost" size="sm" icon="arrow-left" x-on:click="focused = '#rg-admin-funnel-open-{{ $funnel['id'] }}'; $dispatch('open-funnel', { id: '' })" data-testid="funnel-back">All funnels and goals</x-admin.ui.button>
        </div>

        @unless ($reads)
            <x-admin.ui.inline-notice tone="info" data-testid="funnel-not-counted">
                The steps of the visits are being brought up to date, so nothing can be counted for now.
            </x-admin.ui.inline-notice>
        @endunless

        <x-admin.ui.card flush>
            <div class="rg-admin-funnel__head">
                <div class="rg-admin-funnel__heading">
                    <h2 class="rg-admin-funnel__title" tabindex="-1" data-testid="funnel-title">{{ $funnel['name'] }}</h2>
                    <ul class="rg-admin-funnel__chips" aria-label="How it counts">
                        @if ($funnel['goal'])
                            <li><x-admin.ui.icon name="target" :size="13" />{{ $funnel['builtIn'] ? 'Built-in goal' : 'Goal' }}</li>
                        @endif
                        <li><x-admin.ui.icon name="list-checks" :size="13" />{{ $funnel['inOrder'] ? 'In this order' : 'In any order' }}</li>
                        <li><x-admin.ui.icon name="timer" :size="13" />{{ $funnel['window'] }}</li>
                        @foreach ($funnel['who'] as $who)
                            <li><x-admin.ui.icon :name="$loop->first && $who === 'Everyone' ? 'users' : 'filter'" :size="13" />{{ $who }}</li>
                        @endforeach
                        @if ($funnel['campaigns'] !== null)
                            <li data-testid="funnel-campaigns"><x-admin.ui.icon name="megaphone" :size="13" />The goal of {{ $funnel['campaigns'] }}</li>
                        @endif
                        @if ($funnel['flows'] !== null)
                            <li data-testid="funnel-flows"><x-admin.ui.icon name="gamepad-2" :size="13" />The goal of {{ $funnel['flows'] }}</li>
                        @endif
                        @if ($funnel['networks'] !== null)
                            <li data-testid="funnel-networks"><x-admin.ui.icon name="arrow-up-right" :size="13" />Postback to {{ $funnel['networks'] }}</li>
                        @endif
                        @if ($funnel['price'] !== null)
                            <li data-testid="funnel-price"><x-admin.ui.icon name="circle-dollar-sign" :size="13" />Worth {{ $funnel['price'] }}</li>
                        @endif
                    </ul>
                </div>
                <div class="rg-admin-funnel__actions">
                    <x-admin.ui.row-menu id="rg-admin-funnel-with" label="Compare with another funnel" text="Compare with…" icon="columns-2" data-testid="funnel-with">
                        @foreach (['own' => 'Funnels', 'goals' => 'Goals', 'builtIn' => 'Built-in goals'] as $kind => $title)
                            @if ($offered[$kind] !== [])
                                <div class="rg-admin-menu__caption" role="presentation">{{ $title }}</div>
                                @foreach ($offered[$kind] as $offer)
                                    <x-admin.ui.menu-item :icon="$kind === 'own' ? 'filter' : 'target'" :hint="$offer['steps']" x-on:click="$dispatch('look-at-funnel', { with: '{{ $offer['id'] }}' })">{{ $offer['name'] }}</x-admin.ui.menu-item>
                                @endforeach
                            @endif
                        @endforeach
                    </x-admin.ui.row-menu>
                    @if (! $funnel['builtIn'] && ! $funnel['archived'])
                        <x-admin.ui.button icon="pencil" x-on:click="$dispatch('build-funnel', { what: '{{ $funnel['id'] }}' })" data-testid="funnel-edit">Edit</x-admin.ui.button>
                    @endif
                    <x-admin.ui.button icon="copy-plus" x-on:click="$dispatch('build-funnel', { what: 'copy-{{ $funnel['id'] }}' })" data-testid="funnel-copy">Duplicate</x-admin.ui.button>
                    @if (! $funnel['builtIn'])
                        <x-admin.ui.row-menu id="rg-admin-funnel-more" :label="'More actions for '.$funnel['name']" data-testid="funnel-more">
                            @if ($funnel['archived'])
                                <x-admin.ui.menu-item icon="archive-restore" :hint="$funnel['networks'] !== null ? 'Its postbacks stay off' : null" wire:click="unarchive({{ $funnel['id'] }}, {{ $funnel['version'] }})">Take out of the archive</x-admin.ui.menu-item>
                            @else
                                <x-admin.ui.menu-item icon="archive" :hint="'Kept to be read, offered nowhere'.($funnel['networks'] !== null ? '; its postbacks are switched off' : '')" wire:click="archive({{ $funnel['id'] }}, {{ $funnel['version'] }})">Archive</x-admin.ui.menu-item>
                            @endif
                            <div class="rg-admin-menu__separator" role="separator"></div>
                            <x-admin.ui.menu-item icon="trash-2" tone="danger" :disabled="$funnel['keptFor'] !== null" :hint="$funnel['keptFor']" wire:click="delete({{ $funnel['id'] }}, {{ $funnel['version'] }})">Delete</x-admin.ui.menu-item>
                        </x-admin.ui.row-menu>
                    @endif
                </div>
            </div>

            <dl class="rg-admin-stats rg-admin-funnel__stats" data-testid="funnel-stats">
                @php
                    $unseen = 'not recorded in full in '.$days['before'];
                    $was = fn (?string $figure): ?string => $earlier === null ? null : 'was '.$figure;
                    $stats = $now === null ? [] : array_filter([
                        ['Entered', number_format($now->people[0]), $blind === 0 && $earlier !== null ? $unseen : $was(number_format($earlier?->people[0] ?? 0))],
                        [$funnel['goal'] ? 'Reached the goal' : 'Got to the end', number_format($now->converted()), $blind !== null && $earlier !== null ? $unseen : $was(number_format($earlier?->converted() ?? 0))],
                        ['Conversion', $report->conversion($now), $earlier === null ? ($now->open > 0 && ! $now->isTooEarly() ? 'of those whose time is over' : null) : $changed['text'].' against '.$days['before']],
                        $now->open > 0 ? ['Still have time', number_format($now->open), 'not at the end yet'] : null,
                    ]);
                @endphp
                @forelse ($stats as [$label, $value, $note])
                    <div class="rg-admin-stat">
                        <dt class="rg-admin-stat__label">{{ $label }}</dt>
                        <dd class="rg-admin-stat__value">{{ $value }}</dd>
                        @if ($note !== null)
                            <dd class="rg-admin-funnel__stat-note">{{ $note }}</dd>
                        @endif
                    </div>
                @empty
                    @foreach (['Entered', $funnel['goal'] ? 'Reached the goal' : 'Got to the end', 'Conversion'] as $label)
                        <div class="rg-admin-stat">
                            <dt class="rg-admin-stat__label">{{ $label }}</dt>
                            <dd class="rg-admin-stat__value">
                                @if ($failed || ! $reads)
                                    —
                                @else
                                    <x-admin.ui.skeleton width="64px" height="20px" class="rg-admin-funnel__skeleton" />
                                @endif
                            </dd>
                        </div>
                    @endforeach
                @endforelse
            </dl>

            <div class="rg-admin-funnel__controls">
                {{-- What is looked at is the page's own state, so the address names it: asked for by an event. --}}
                <div class="rg-admin-funnel__switch" wire:key="funnel-before-{{ $before && $comparison === null && $days['before'] !== null ? 'on' : 'off' }}" x-data="{ before: @js($before && $comparison === null && $days['before'] !== null) }" x-init="$watch('before', (before) => $dispatch('look-at-funnel', { before: before ? '1' : '' }))">
                <x-admin.ui.switch
                    id="rg-admin-funnel-before"
                    layout="row"
                    label="Compare with the period before"
                    :checked="$before && $comparison === null && $days['before'] !== null"
                    :disabled="$comparison !== null || $days['before'] === null"
                    :on-hint="$days['before'] === null ? 'Nothing earlier is kept to compare these days with.' : 'A pale bar under each step shows '.$days['before'].'.'"
                    :off-hint="$comparison !== null ? 'Off while two funnels are compared.' : ($days['before'] === null ? 'Nothing earlier is kept to compare these days with.' : 'Shows '.$days['before'].' under each step.')"
                    x-model="before"
                    data-testid="funnel-before"
                />
                </div>
                <div x-data="{ by: @js($split) }" x-init="$watch('by', (split) => $dispatch('look-at-funnel', { split }))">
                    <x-admin.ui.filter-dropdown id="rg-admin-funnel-split" label="Breakdown" :value="$split" :options="collect($splits)->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])->values()->all()" x-model="by" data-testid="funnel-split" />
                </div>
            </div>
        </x-admin.ui.card>

        @if ($failed)
            <x-admin.ui.inline-notice tone="warning" data-testid="funnel-failed">
                It couldn’t be counted. Try again in a few minutes, or over fewer days.
                <x-slot:actions><x-admin.ui.button size="sm" icon="refresh-cw" wire:click="refreshFigures">Count again</x-admin.ui.button></x-slot:actions>
            </x-admin.ui.inline-notice>
        @endif

        @if ($failedBefore)
            <x-admin.ui.inline-notice tone="warning" data-testid="funnel-failed-before">
                {{ ucfirst($days['before']) }} couldn’t be counted, so there is nothing to compare with.
                <x-slot:actions><x-admin.ui.button size="sm" icon="refresh-cw" wire:click="refreshFigures">Count again</x-admin.ui.button></x-slot:actions>
            </x-admin.ui.inline-notice>
        @endif

        @if ($funnel['builtIn'])
            <x-admin.ui.inline-notice tone="info" data-testid="funnel-built-in">A goal the site comes with: it counts when {{ $funnel['reached'] }}, {{ lcfirst($funnel['window']) }}. What it counts doesn’t change. Duplicate makes a funnel of your own to change.</x-admin.ui.inline-notice>
        @elseif ($funnel['archived'])
            <x-admin.ui.inline-notice tone="info" data-testid="funnel-archived">Archived: it can still be read, but nothing offers it.</x-admin.ui.inline-notice>
        @endif

        @foreach ($notes as $note)
            <x-admin.ui.inline-notice :tone="$note['tone']" data-testid="funnel-note" wire:key="funnel-note-{{ $loop->index }}">{{ $note['text'] }}</x-admin.ui.inline-notice>
        @endforeach

        @if ($comparison !== null)
            @include('livewire.admin.funnel-screen.comparison')
        @elseif (! $failed && $reads)
            @include('livewire.admin.funnel-screen.steps')
        @endif

        @if ($groups !== null || $split !== '')
            @include('livewire.admin.funnel-screen.split')
        @endif

        @if ($comparison === null && $spent !== null && $reads)
            @include('livewire.admin.funnel-screen.cost')
        @endif

        @if ($comparison === null && $postbacks !== null)
            @livewire('admin.goal-postbacks', $postbacks['given'], key($postbacks['key']))
        @endif

        <div class="rg-admin-funnel__foot">
            @if ($waiting > 0)
                <span aria-live="polite" data-testid="funnel-counting">Counting…</span>
                <span wire:key="funnel-read-{{ $asked }}" x-init="$wire.readNext()" hidden></span>
            @elseif ($readAt !== null)
                <span data-testid="funnel-read-at">Figures read {{ $readAt }} UTC</span>
            @endif
            {{-- There while they are counted, or can't be: it goes on where a request that failed left off. --}}
            <x-admin.ui.button variant="ghost" size="sm" icon="refresh-cw" wire:click="refreshFigures" wire:loading.attr="disabled" wire:target="refreshFigures" data-testid="funnel-refresh">Refresh</x-admin.ui.button>
        </div>
    @endif
</div>
