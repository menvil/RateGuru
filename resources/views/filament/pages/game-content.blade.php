@php
    /*
     * A game's Content tab (EditGameContent): a bar with the set's four parts
     * — Rounds, Results, Personas, Usage — over the whole width; under it the
     * game's content sets down the left, the one on screen marked, with its
     * name and tools under the list; on Rounds the set's rounds in a column
     * beside them; the round, Results, Personas or Usage in the middle; and
     * on Rounds the round's live preview on the right, the site's own game
     * screen as a phone shows it, unsaved edits included. Below 1600 the
     * preview opens over the page from Preview round.
     * The whole set is one draft until Save in the top bar; the browser counts
     * what is unsaved (filament.pages.editor.script) and asks before the page
     * is left with unsaved changes. Each round says, as it stands, what keeps
     * it from being published.
     */
    // Rounds compare by their key, and their order as one value: moving a round is one change.
    $order = fn (string $rounds): string => "({$rounds} ?? []).map((round) => round.key).join()";
    $byKey = fn (string $rounds): string => "Object.fromEntries(({$rounds} ?? []).map((round) => [round.key, round]))";
    // Personas compare by who they are: each one's choice in a round is one change.
    $byPersona = fn (string $personas): string => "Object.fromEntries(({$personas} ?? []).map((persona) => [persona.user_id, persona.picks]))";
    $draft = '{ scoring: $wire.scoring, order: '.$order('$wire.rounds').', rounds: '.$byKey('$wire.rounds').', profiles: $wire.profiles, personas: '.$byPersona('$wire.personas').', uploads: Object.keys($wire.uploads ?? {}).filter((key) => $wire.uploads[key]).length }';
    $saved = '{ ...$wire.saved, order: '.$order('$wire.saved.rounds').', rounds: '.$byKey('$wire.saved.rounds').', personas: '.$byPersona('$wire.saved.personas').', uploads: 0 }';
    $live = $liveUrl !== null && $pane === 'rounds';
@endphp

<div
    class="rg-admin rg-admin-screen rg-admin-games"
    x-data="{ preview: false }"
    x-on:keydown.escape.window="preview = false"
    x-effect="$store.adminEditor.changes = rgAdminEditorListChanges({{ $draft }}, {{ $saved }}); $store.adminEditor.blocked = $wire.stale"
    x-on:beforeunload.window="if (! $store.adminEditor.leaving && rgAdminEditorListChanges({{ $draft }}, {{ $saved }}) > 0) { $event.preventDefault(); $event.returnValue = '' }"
>
    @include('filament.pages.editor.script')
    @include('filament.pages.games.editor-header', ['header' => $header])

    {{-- The set's four parts over the whole width, the sets themselves down the left. --}}
    <div class="rg-admin-games__content-bar">
        <x-admin.ui.segmented
            label="Content"
            :options="['rounds' => 'Rounds', 'results' => 'Results'.($resultIssues > 0 ? ' · '.$resultIssues.' to fix' : ''), 'personas' => 'Personas'.($personaCount > 0 ? ' · '.$personaCount : ''), 'usage' => 'Usage']"
            :value="$pane"
            class="rg-admin-games__content-tabs"
            wire:model.live="pane"
        />
        <span class="rg-admin-games__note rg-admin-games__content-note">{{ match ($pane) {
            'personas' => 'Personas answer this set’s rounds: rivals in a duel, and the results players are compared with.',
            'usage' => 'Where this set plays: chosen in Flow, frozen in Versions.',
            default => 'Rounds, results and Personas’ answers belong to this set.',
        } }}</span>
    </div>

    <div @class(['rg-admin-games__workspace', 'rg-admin-games__workspace--rounds' => $pane === 'rounds', 'rg-admin-games__workspace--live' => $live])>
        <aside class="rg-admin-games__pane rg-admin-games__pane--sets" aria-label="Content sets">
            <div class="rg-admin-games__pane-inner">
                @include('filament.pages.games.content.sets')
            </div>
        </aside>

        @if ($pane === 'rounds')
            <aside class="rg-admin-games__pane rg-admin-games__pane--rounds" aria-label="Rounds">
                <div class="rg-admin-games__pane-inner">
                    @include('filament.pages.games.content.rounds')
                </div>
            </aside>
        @endif

        <section class="rg-admin-games__stage" aria-live="polite">
            <div class="rg-admin-games__stage-inner">
                @if ($stale)
                    <x-admin.ui.inline-notice tone="warning">
                        Someone saved this content set after you opened it. Reload to see their changes; what you changed here is replaced.
                        <x-slot:actions>
                            <x-admin.ui.button size="sm" icon="refresh-cw" wire:click="reload">Reload</x-admin.ui.button>
                        </x-slot:actions>
                    </x-admin.ui.inline-notice>
                @endif

                @if ($setArchived)
                    <x-admin.ui.inline-notice tone="info">
                        This content set is archived. It can’t be published until it is restored.
                        <x-slot:actions>
                            <x-admin.ui.button size="sm" icon="archive-restore" wire:click="restoreSet">Restore set</x-admin.ui.button>
                        </x-slot:actions>
                    </x-admin.ui.inline-notice>
                @endif

                @if ($pane === 'results')
                    @include('filament.pages.games.content.results')
                @elseif ($pane === 'personas')
                    @include('filament.pages.games.content.personas')
                @elseif ($pane === 'usage')
                    @include('filament.pages.games.content.usage')
                @elseif ($round !== null)
                    @include('filament.pages.games.content.round')
                @else
                    <x-admin.ui.card>
                        <x-admin.ui.empty-state icon="columns-2" title="Add the first round">
                            A round is a question with two images. Five rounds is a good length for acquisition traffic.
                            <x-slot:action>
                                <x-admin.ui.button size="sm" variant="primary" icon="plus" wire:click="addRound">Add round</x-admin.ui.button>
                            </x-slot:action>
                        </x-admin.ui.empty-state>
                    </x-admin.ui.card>
                @endif
            </div>
        </section>

        @if ($live)
            @include('filament.pages.games.content.live-preview')
        @endif
    </div>

    @if ($picker !== null)
        @include('filament.pages.games.post-picker')
    @endif

    @if ($editing !== null)
        @include('filament.pages.games.content.profile-drawer')
    @endif

    @if ($personaPicker !== null)
        @include('filament.pages.games.content.persona-drawer')
    @endif

    @if ($confirmingSet !== null)
        <x-admin.ui.confirm-dialog
            id="rg-admin-game-set"
            :tone="$confirmingSet === 'delete' ? 'danger' : 'warning'"
            :icon="$confirmingSet === 'delete' ? 'trash-2' : 'archive'"
            :title="$confirmingSet === 'delete' ? 'Delete this content set?' : 'Archive this content set?'"
            x-on:dismiss="$wire.closeSet()"
        >
            <p>{{ $confirmingSet === 'delete' ? 'Its rounds and profiles go with it. Pictures only it shows are released.' : 'It can no longer be published until it is restored. Published versions keep their own copy.' }}</p>
            <x-slot:actions>
                <x-admin.ui.button x-on:click="dismiss()" autofocus>Cancel</x-admin.ui.button>
                <x-admin.ui.button :variant="$confirmingSet === 'delete' ? 'danger' : 'primary'" wire:click="confirmSet" x-on:click="$store.adminEditor.leaving = true">{{ $confirmingSet === 'delete' ? 'Delete set' : 'Archive set' }}</x-admin.ui.button>
            </x-slot:actions>
        </x-admin.ui.confirm-dialog>
    @endif
</div>
