@php
    /*
     * One medal (EngagementMedalPage): the header band with its status and
     * figures, the tabs, and the open tab. Everything is one draft, saved
     * together from the top bar; the browser counts the unsaved changes from
     * the draft against `saved` (filament.pages.editor.script).
     */
    use App\Actions\Engagement\SaveEngagementMedalAction;
    use App\Filament\Pages\EngagementMedalPage;
    use App\Filament\Pages\EngagementMedalsPage;

    $tabs = collect(EngagementMedalPage::TABS)->map(fn (string $label, string $id): array => [
        'id' => $id,
        'label' => $label === 'Condition' && $data['type'] === 'tiers' ? 'Condition and tiers' : $label,
        'href' => EngagementMedalPage::getUrl(['medal' => $saved['key'], ...($id === 'general' ? [] : ['tab' => $id])]),
        'attributes' => ['x-on:click' => "if (! (\$event.metaKey || \$event.ctrlKey || \$event.shiftKey || \$event.altKey)) { \$event.preventDefault(); \$wire.\$set('tab', '{$id}') }"],
    ])->values()->all();

    $tones = ['active' => 'success', 'draft' => 'neutral', 'archived' => 'outline'];
    $tiers = $data['type'] === 'tiers';
    $first = $byTier[1] ?? 0;
@endphp

<div
    class="rg-admin rg-admin-screen"
    x-data
    x-effect="$store.adminEditor.changes = rgAdminEditorChanges($wire.data, $wire.saved)"
    x-on:beforeunload.window="if (rgAdminEditorChanges($wire.data, $wire.saved) > 0) { $event.preventDefault(); $event.returnValue = '' }"
>
    @include('filament.pages.editor.script')

    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-medal-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-medal-title" class="rg-admin-page-header__title">
                {{ $saved['name'] }}
                <x-admin.ui.badge :tone="$tones[$saved['status']] ?? 'neutral'">{{ EngagementMedalsPage::STATUSES[$saved['status']] ?? $saved['status'] }}</x-admin.ui.badge>
            </h1>
            <p class="rg-admin-page-header__description">{{ $saved['description'] !== '' ? $saved['description'] : 'No description yet.' }}</p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">{{ $tiers ? 'Have Bronze or higher' : 'Have it now' }}</dt>
                <dd class="rg-admin-stat__value">{{ number_format($tiers ? $first : $have) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Of members</dt>
                <dd class="rg-admin-stat__value">{{ $members > 0 ? round(($tiers ? $first : $have) * 100 / $members, 1) : 0 }}%</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        @if ($errors->isNotEmpty())
            <x-admin.ui.inline-notice tone="warning">
                Some values can’t be saved yet. Each field says what to change{{ $errors->hasAny(['data.condition', 'data.tiers', 'data.tiers.*']) ? ', the condition and the tiers on their tab' : '' }}.
            </x-admin.ui.inline-notice>
        @endif

        <x-admin.ui.tabs label="Medal" :active="$tab" :items="$tabs" />

        @include('filament.pages.engagement-medal.'.$tab)
    </div>
</div>
