{{--
    Growth → Notifications, Messages: each kind of push in the order of its
    priority — whether it is sent, its English title and text, a preview in
    the language chosen above, and how far its translations have come. The
    English is saved card by card; the translations are Translation
    Center's, where a translation made from older English is marked and
    keeps going out until it is updated.
--}}
@php
    $languageOptions = collect($locales)->map(fn (string $label, string $code): array => ['value' => $code, 'label' => $label, 'meta' => $code])->values()->all();
@endphp

<x-admin.ui.card title="Preview in" description="One a day at most, sent at 19:00 in each person’s own time. If several are due the same day, the first in this order goes. Words in braces are filled when a push is sent; the preview fills them with examples.">
    <x-admin.ui.combobox
        id="rg-admin-push-preview-locale"
        label="Language"
        :options="$languageOptions"
        :value="$previewLocale"
        search-placeholder="Search languages"
        empty="No language matches."
        wire:key="push-preview-locale-{{ $previewLocale }}"
        x-on:choose="$event.preventDefault(); $wire.set('previewLocale', $event.detail.value)"
    />
</x-admin.ui.card>

@foreach ($kinds as $index => $kind)
    @php
        $key = $kind->value;
        $preview = $previews[$key] ?? null;
        $progress = $translations[$key] ?? ['done' => 0, 'missing' => []];
    @endphp

    <x-admin.ui.card id="push-message-{{ $key }}" :title="($index + 1).'. '.$kind->label()" :description="$kind->description()" wire:key="push-message-{{ $key }}">
        <div class="rg-admin-push__message">
            <div class="rg-admin-push__fields">
                <x-admin.ui.switch
                    id="rg-admin-push-enabled-{{ $key }}"
                    label="Send it"
                    :checked="(bool) ($drafts[$key]['enabled'] ?? false)"
                    on-hint="Sent when it is due."
                    off-hint="Never sent; the next one in the order goes instead."
                    wire:model="drafts.{{ $key }}.enabled"
                />
                <x-admin.ui.text-field
                    id="rg-admin-push-title-{{ $key }}"
                    label="Title"
                    tag="English · up to 60"
                    wire:model="drafts.{{ $key }}.title"
                    :error="$errors->first('drafts.'.$key.'.title') ?: null"
                />
                <x-admin.ui.textarea
                    id="rg-admin-push-body-{{ $key }}"
                    label="Text"
                    hint="English"
                    rows="2"
                    limit="160"
                    :value="$drafts[$key]['body'] ?? ''"
                    wire:model="drafts.{{ $key }}.body"
                    :error="$errors->first('drafts.'.$key.'.body') ?: null"
                />
                <div class="rg-admin-push__actions">
                    <x-admin.ui.button variant="primary" icon="save" wire:click="saveMessage('{{ $key }}')" wire:loading.attr="disabled">Save</x-admin.ui.button>
                </div>
            </div>

            <div class="rg-admin-push__side">
                @if ($preview !== null)
                    <div class="rg-admin-push__preview" lang="{{ $previewLocale }}" dir="{{ $previewDirection }}" aria-label="Preview">
                        <span class="rg-admin-push__preview-app">{{ $siteName }} · now</span>
                        <strong class="rg-admin-push__preview-title">{{ $preview['title'] }}</strong>
                        <span class="rg-admin-push__preview-body">{{ $preview['body'] }}</span>
                    </div>
                    @unless ($preview['translated'])
                        <p class="rg-admin-table__meta">Not fully translated into this language: what is missing goes out in English.</p>
                    @endunless
                @endif

                <p class="rg-admin-table__meta">
                    Translated into {{ $progress['done'] }} of {{ $languageCount }} languages.
                    @if ($progress['missing'] !== [])
                        Missing: {{ implode(', ', array_slice($progress['missing'], 0, 8)) }}{{ count($progress['missing']) > 8 ? ' and '.(count($progress['missing']) - 8).' more' : '' }}.
                    @endif
                </p>
                <a class="rg-admin-link" href="{{ \App\Filament\Pages\TranslationCenterPage::getUrl(['section' => 'push_messages', 'locale' => $progress['missing'][0] ?? ($previewLocale !== 'en' ? $previewLocale : null)]) }}">Translations in Translation Center</a>
            </div>
        </div>
    </x-admin.ui.card>
@endforeach
