{{--
    Where pictures and video are served from (docs/architecture/media.md, "The
    media address"): one address for the whole site, checked with a picture the
    site has before it is saved. Under it, the services they can be kept at
    (App\Livewire\Admin\MediaStores).
--}}
<x-admin.ui.card
    title="Pictures and video"
    description="The address every picture and video on the site is served from. It stays the same whichever service answers at it, so moving between services never breaks a link someone shared."
>
    <x-admin.ui.text-field
        label="Media address"
        id="rg-admin-settings-media-url"
        :value="$data['media_url']"
        placeholder="https://media.example.com"
        hint="Empty, pictures and video come from the site’s own address. Save first asks the new address for a picture the site has, and refuses it when the answer is not that picture."
        :error="$errors->first('data.media_url') ?: null"
        maxlength="255"
        inputmode="url"
        autocomplete="off"
        spellcheck="false"
        data-testid="settings-media-url"
        wire:model="data.media_url"
    />
</x-admin.ui.card>

<livewire:admin.media-stores />
