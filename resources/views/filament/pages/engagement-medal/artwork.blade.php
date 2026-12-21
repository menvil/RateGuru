{{--
    A medal's Artwork tab: a picture for the medal — or one for each tier of
    a medal in tiers — stored the moment it is chosen, replaced or removed;
    without one, members see the placeholder. Then the first picture at the
    sizes the site shows it at.
--}}
<x-admin.ui.card title="Artwork" description="PNG, JPG or WebP, at least 256 × 256; one that is not square is cut to its centre square. Without a picture, members see the placeholder. A picture is saved as soon as it is chosen.">
    <div class="rg-admin-engagement-medal__art-grid">
        @foreach ($art as $slot)
            <div class="rg-admin-engagement-medal__art-slot" wire:key="art-{{ $slot['tier'] }}">
                @include('filament.pages.engagement-medal.art', ['url' => $slot['url'], 'tier' => $slot['tier'], 'size' => 88, 'alt' => $saved['name'].' · '.$slot['label']])
                <div>
                    <div class="rg-admin-table__primary">{{ $slot['label'] }}</div>
                    <div class="rg-admin-table__meta">{{ $slot['url'] !== null ? ($slot['name'] ?? 'Uploaded') : 'Placeholder' }}</div>
                </div>
                <span class="rg-admin-engagement-medal__art-actions">
                    <label class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm" for="rg-admin-medal-art-{{ $slot['tier'] }}">
                        <x-admin.ui.icon name="upload" :size="14" />
                        {{ $slot['url'] !== null ? 'Replace' : 'Upload' }}
                    </label>
                    <input id="rg-admin-medal-art-{{ $slot['tier'] }}" type="file" accept="image/jpeg,image/png,image/webp" class="rg-admin-sr-only" aria-label="Picture for {{ $slot['label'] }}" wire:model="artUploads.{{ $slot['tier'] }}" />
                    @if ($slot['url'] !== null)
                        <x-admin.ui.icon-button variant="ghost" size="sm" icon="trash-2" :label="'Remove the picture for '.$slot['label']" wire:click="removeArt({{ $slot['tier'] }})" />
                    @endif
                </span>
                <div wire:loading wire:target="artUploads.{{ $slot['tier'] }}" class="rg-admin-hint">Uploading…</div>
                @error('artUploads.'.$slot['tier'])
                    <p class="rg-admin-error" role="alert"><x-admin.ui.icon name="circle-alert" :size="12" /> {{ $message }}</p>
                @enderror
            </div>
        @endforeach
    </div>
</x-admin.ui.card>

<x-admin.ui.card title="Sizes on the site" :description="'As members see '.($art[0]['label'] === 'Medal' ? 'it' : 'the first tier').'.'">
    <div class="rg-admin-engagement-medal__sizes">
        @foreach ([[96, 'Showcase'], [48, 'Notification'], [20, 'Next to a nickname']] as [$size, $where])
            <figure>
                @include('filament.pages.engagement-medal.art', ['url' => $art[0]['url'], 'tier' => $art[0]['tier'], 'size' => $size, 'alt' => $saved['name']])
                <figcaption class="rg-admin-hint">{{ $where }} · {{ $size }} px</figcaption>
            </figure>
        @endforeach
    </div>
</x-admin.ui.card>
