{{--
    Growth → Notifications, Asking: the moments the site asks people to turn
    notifications on at, the days it stays quiet after "Not now", and the
    window's four texts — part of the site's interface (lang/*/push.php),
    shipped translated with the code, shown here in English only.
--}}
<x-admin.ui.card title="When to ask" description="The site’s own window, at a good moment only — never on a page’s load. The browser’s question comes only after Notify me. A person who answered it either way is never asked again.">
    <div class="rg-admin-push__fields">
        @foreach ($askChoices as $moment)
            <x-admin.ui.checkbox
                id="rg-admin-push-moment-{{ $moment->value }}"
                :label="$moment->label()"
                wire:model="askMoments.{{ $moment->value }}"
            />
        @endforeach
        <x-admin.ui.text-field
            id="rg-admin-push-again-days"
            label="Quiet after “Not now”"
            tag="days, 1 to 90"
            type="number"
            min="1"
            max="90"
            wire:model="askAgainDays"
            :error="$errors->first('askAgainDays') ?: null"
        />
        <div class="rg-admin-push__actions">
            <x-admin.ui.button variant="primary" icon="save" wire:click="saveAsking" wire:loading.attr="disabled">Save</x-admin.ui.button>
        </div>
    </div>
</x-admin.ui.card>

<x-admin.ui.card title="Installing the app" description="The site offered as an app at the same good moments, never beside the window above: Chrome’s and Edge’s own Install, and how to add the site in Safari. Never to someone who has the app. An iPhone that is asked about notifications is asked to add the site there instead." data-testid="push-installing">
    <div class="rg-admin-push__fields">
        <x-admin.ui.segmented label="Who is offered the app" :options="$modes" :value="$installMode" wire:model="installMode" />
        @foreach ($installChoices as $platform)
            <x-admin.ui.checkbox
                id="rg-admin-install-platform-{{ $platform->value }}"
                :label="$platform->label().' — '.$platform->help()"
                wire:model="installPlatforms.{{ $platform->value }}"
            />
        @endforeach
        <div class="rg-admin-push__actions">
            <x-admin.ui.button variant="primary" icon="save" wire:click="saveInstalling" wire:loading.attr="disabled">Save</x-admin.ui.button>
        </div>
    </div>
</x-admin.ui.card>

<x-admin.ui.card title="The window’s texts" description="Part of the site’s interface, like its buttons: shipped translated into every installed language with the code, not edited here.">
    <div class="rg-admin-push__fields">
        @foreach ($askTexts as $variant => $when)
            <div class="rg-admin-push__preview" wire:key="push-ask-text-{{ $variant }}">
                <span class="rg-admin-push__preview-app">{{ $when }}</span>
                <strong class="rg-admin-push__preview-title">{{ __('push.ask.'.$variant.'.title', [], 'en') }}</strong>
                <span class="rg-admin-push__preview-body">{{ __('push.ask.'.$variant.'.body', [], 'en') }}</span>
            </div>
        @endforeach
    </div>
</x-admin.ui.card>
