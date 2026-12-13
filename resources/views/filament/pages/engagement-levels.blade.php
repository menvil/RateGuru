@php
    /*
     * Levels and XP (EngagementLevelsPage): the header band with its figures,
     * the tabs, and the open tab. Everything is one draft, saved together from
     * the top bar; the browser counts the unsaved changes from the draft
     * against `saved` (filament.pages.editor.script).
     */
    use App\Filament\Pages\EngagementLevelsPage;

    $tabs = collect(EngagementLevelsPage::TABS)->map(fn (string $label, string $id): array => [
        'id' => $id,
        'label' => $label,
        'href' => EngagementLevelsPage::getUrl($id === 'actions' ? [] : ['tab' => $id]),
        // A real address too: a click with a modifier key opens the tab in a new one.
        'attributes' => ['x-on:click' => "if (! (\$event.metaKey || \$event.ctrlKey || \$event.shiftKey || \$event.altKey)) { \$event.preventDefault(); \$wire.\$set('tab', '{$id}') }"],
    ])->values()->all();

    // Which tabs hold a value Save refused (`data.{tab}.…`), so a refusal on a tab not on screen is not missed.
    $refused = collect($errors->keys())
        ->map(fn (string $key): string => explode('.', $key)[1] ?? '')
        ->filter(fn (string $id): bool => array_key_exists($id, EngagementLevelsPage::TABS))
        ->unique()
        ->map(fn (string $id): string => EngagementLevelsPage::TABS[$id]);
@endphp

<div
    class="rg-admin rg-admin-screen"
    x-data
    x-effect="$store.adminEditor.changes = rgAdminEditorChanges($wire.data, $wire.saved)"
    {{-- The other admin pages are plain links: leaving asks first while anything is unsaved, as the other editors do. --}}
    x-on:beforeunload.window="if (rgAdminEditorChanges($wire.data, $wire.saved) > 0) { $event.preventDefault(); $event.returnValue = '' }"
>
    @include('filament.pages.editor.script')

    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-levels-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-levels-title" class="rg-admin-page-header__title">Levels and XP</h1>
            <p class="rg-admin-page-header__description">
                XP measures taking part and only grows. It comes from games, duels and actions on the site, and sets the site level.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Members with XP</dt>
                <dd class="rg-admin-stat__value">{{ number_format($members) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Median level</dt>
                <dd class="rg-admin-stat__value">{{ $median === null ? '—' : 'Level '.$median }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        @if ($refusal !== null)
            <x-admin.ui.inline-notice tone="warning" data-testid="levels-refusal">{{ $refusal }} Your changes are kept: reload to see what is stored now, or change them and save again.</x-admin.ui.inline-notice>
        @endif

        @if ($refused->isNotEmpty())
            <x-admin.ui.inline-notice tone="warning">
                Some values can’t be saved yet: {{ $refused->join(', ', ' and ') }}. Each field says what to change.
            </x-admin.ui.inline-notice>
        @endif

        <x-admin.ui.tabs label="Levels and XP" :active="$tab" :items="$tabs" />

        @include('filament.pages.engagement-levels.'.$tab)
    </div>
</div>
