{{--
    Where the site's files are served from: pictures and video
    (docs/architecture/media.md, "The media address"), and the pages' scripts,
    styles and fonts (docs/architecture/static-files.md). Each is one address
    for the whole site, checked with a file the site has before it is saved.
    Between them, the services pictures and video can be kept at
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

<x-admin.ui.card
    title="Scripts and styles"
    description="The address the pages’ scripts, styles and fonts are served from. A CDN can stand behind it. This administration always loads its own from the site."
>
    <x-admin.ui.text-field
        label="Address of scripts and styles"
        id="rg-admin-settings-static-url"
        :value="$data['static_url']"
        placeholder="https://static.example.com"
        hint="Empty, they come from the site’s own address. Save first asks the new address for a script, a style and a font of this site, and refuses it when the answer is not those files."
        :error="$errors->first('data.static_url') ?: null"
        maxlength="255"
        inputmode="url"
        autocomplete="off"
        spellcheck="false"
        data-testid="settings-static-url"
        wire:model="data.static_url"
    />
</x-admin.ui.card>
