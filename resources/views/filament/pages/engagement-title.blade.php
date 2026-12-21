@php
    /*
     * One title (EngagementTitlePage): the header band with its status and
     * figures; its name and status; what unlocks it and its kind. One draft,
     * saved from the top bar; the browser counts the unsaved changes
     * (filament.pages.editor.script). A title switched on keeps what unlocks
     * it and its kind, read-only.
     */
    use App\Models\EngagementTitle;

    $tones = ['active' => 'success', 'draft' => 'neutral', 'archived' => 'outline'];
@endphp

<div
    class="rg-admin rg-admin-screen"
    x-data
    x-effect="$store.adminEditor.changes = rgAdminEditorChanges($wire.data, $wire.saved)"
    x-on:beforeunload.window="if (rgAdminEditorChanges($wire.data, $wire.saved) > 0) { $event.preventDefault(); $event.returnValue = '' }"
>
    @include('filament.pages.editor.script')

    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-title-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-title-title" class="rg-admin-page-header__title">
                {{ $saved['name'] }}
                <x-admin.ui.badge :tone="$tones[$saved['status']] ?? 'neutral'">{{ ucfirst($saved['status']) }}</x-admin.ui.badge>
            </h1>
            <p class="rg-admin-page-header__description">{{ $by }}</p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Holders</dt>
                <dd class="rg-admin-stat__value">{{ number_format($holders) }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        @error('data')
            <x-admin.ui.inline-notice tone="warning">{{ $message }}</x-admin.ui.inline-notice>
        @enderror

        @if ($locked)
            <x-admin.ui.inline-notice tone="info">Members hold this title by what unlocks it, so that and its kind stay. Its name and status still change; make a new title to unlock one another way.</x-admin.ui.inline-notice>
        @endif

        <div class="rg-admin-engagement-levels__cards">
            <x-admin.ui.card title="Title" description="The English reference text. Other languages are Translation Center’s, in versions to choose from.">
                <div class="rg-admin-engagement-medal__fields">
                    <x-admin.ui.text-field label="Name" id="rg-admin-engagement-title-name" :value="$data['name']" hint="By the nickname. 24 characters at most." maxlength="24" wire:model="data.name" />
                    <div class="rg-admin-field">
                        <div class="rg-admin-field__head"><span class="rg-admin-label">Status</span></div>
                        <x-admin.ui.segmented label="Status" :value="$data['status']" :options="$locked ? ['active' => 'Active', 'archived' => 'Archived'] : ['draft' => 'Draft', 'active' => 'Active', 'archived' => 'Archived']" wire:model.live="data.status" />
                        <p class="rg-admin-hint">Active: unlocked and shown. Archived: no longer unlocked, and shown by nobody.</p>
                    </div>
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

            <x-admin.ui.card title="Unlocked by">
                <fieldset class="rg-admin-engagement-medal__fieldset rg-admin-engagement-medal__fields" @disabled($locked)>
                    <x-admin.ui.segmented label="Unlocked by" :value="$data['by']" :options="EngagementTitle::UNLOCKS" wire:model.live="data.by" />
                    @if ($data['by'] === EngagementTitle::BY_MEDAL)
                        <div class="rg-admin-field">
                            <label class="rg-admin-label" for="rg-admin-engagement-title-medal">Medal</label>
                            <select id="rg-admin-engagement-title-medal" class="rg-admin-condition__select" wire:model.live="data.medal">
                                @foreach ($medals as $key => $name)
                                    <option value="{{ $key }}">{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if ($tiers !== [])
                            <div class="rg-admin-field">
                                <label class="rg-admin-label" for="rg-admin-engagement-title-tier">Tier</label>
                                <select id="rg-admin-engagement-title-tier" class="rg-admin-condition__select" wire:model.live="data.tier">
                                    <option value="0">Any tier</option>
                                    @foreach ($tiers as $position => $name)
                                        <option value="{{ $position }}">{{ $name }} or higher</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                    @elseif ($data['by'] === EngagementTitle::BY_LEVEL)
                        <div class="rg-admin-field">
                            <label class="rg-admin-label" for="rg-admin-engagement-title-level">Level</label>
                            <select id="rg-admin-engagement-title-level" class="rg-admin-condition__select" wire:model.live="data.level">
                                @foreach ($levels as $position => $name)
                                    <option value="{{ $position }}">{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @else
                        <div class="rg-admin-field">
                            <label class="rg-admin-label" for="rg-admin-engagement-title-board">Leaderboard</label>
                            <select id="rg-admin-engagement-title-board" class="rg-admin-condition__select" wire:model.live="data.board">
                                @foreach ($boards as $key => $name)
                                    <option value="{{ $key }}">{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <x-admin.ui.number-stepper label="Place, or better" id="rg-admin-engagement-title-place" :value="$data['place']" :min="1" :max="100" wire:model.live.debounce.400ms="data.place">
                            <x-slot:unit>when a period closes</x-slot:unit>
                        </x-admin.ui.number-stepper>
                    @endif
                    <x-admin.ui.segmented label="Kind" :value="$data['kind']" :options="['permanent' => 'Kept once unlocked', 'holder' => 'Held by one at a time']" wire:model.live="data.kind" />
                    <p class="rg-admin-hint">Held by one at a time: the board’s latest winners hold it, and it passes on at the next close. Only a place unlocks such a title.</p>
                </fieldset>
            </x-admin.ui.card>
        </div>
    </div>
</div>
