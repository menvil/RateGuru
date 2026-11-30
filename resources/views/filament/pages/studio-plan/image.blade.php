{{--
    Step 1 · Image. The plan's photo — previewed, with what it is, Replace
    and Remove from draft — or, while there is none, where one comes from:
    the computer, through Upload image or dropped on the drop zone, a direct
    link to an image, or a public social post. Nothing waits for Save: a file
    is uploaded, stored on the plan (a new publication's Draft made for it
    first) and analysed the moment it is chosen, and a link is imported once
    it is complete. A file dropped on the photo replaces it the same way.

    The browser's half: the preview of a chosen file at once, in place of
    where photos come from until the upload is over, the upload's progress —
    Uploading photo…, then Processing photo… while the server stores it — and
    an import's, announced as `rg-studio-photo-phase` to the analysis card
    beside it and to Continue. The chosen file stays shown until the photo
    the server kept has loaded in its place, so the photo never blinks out.
    One photo at a time: nothing new is taken while one is on its way. A link
    is sent only once it is a whole address, after typing has paused, and
    never twice running — the server says what was kept, and the browser
    forgets what it sent once a photo is kept or removed.

    Beside it, Photo analysis of the saved photo (StudioPlanImageAnalysisCard),
    drawn afresh for every photo so it is always about the one shown.
--}}
@php
    $hasPhoto = $shownPhoto !== null;
@endphp
<div
    class="rg-admin-studio__columns rg-admin-studio__columns--photo"
    x-data="{
        phase: '',
        progress: 0,
        name: '',
        // The chosen file's address, kept until another is chosen — an image losing it would blank before it hides.
        preview: null,
        previewing: false,
        // Whether the plan has a saved photo, as the server last said.
        saved: false,
        dragging: false,
        replacing: false,
        imported: { link: '' },
        incomplete: { link: false },
        // Undoes the watch x-init puts on the start of an upload.
        stopWatchingStart: null,
        destroy() {
            this.stopWatchingStart?.()
        },
        get busy() {
            return this.phase !== ''
        },
        begin(phase) {
            this.phase = phase
            window.dispatchEvent(new CustomEvent('rg-studio-photo-phase', { detail: { phase } }))
        },
        finish() {
            this.progress = 0
            this.begin('')

            // The photo the server kept may still be loading: the chosen file stays in its place until it has.
            const kept = this.$refs.kept

            if (! this.previewing || ! kept || kept.complete) {
                this.previewing = false

                return
            }

            kept.addEventListener('load', () => this.previewing = false, { once: true })
            kept.addEventListener('error', () => this.previewing = false, { once: true })
        },
        send(file) {
            this.dragging = false

            if (! file || this.busy) {
                return
            }

            if (this.preview) {
                URL.revokeObjectURL(this.preview)
            }

            this.name = file.name
            this.preview = URL.createObjectURL(file)
            this.previewing = true
            this.begin('uploading')
            this.$wire.upload('photo', file, () => this.finish(), () => this.finish(), (event) => {
                this.progress = event.detail.progress

                if (this.progress >= 100 && this.phase === 'uploading') {
                    this.begin('processing')
                }
            }, () => this.finish())
        },
        importFrom(source, value) {
            const url = (value ?? '').trim()

            // Complete enough to send: a web address with a dotted host, its
            // port and a punycode or non-Latin name included. The server holds
            // it to the real rules.
            this.incomplete[source] = url !== '' && ! /^https?:\/\/[^\s\/?#:]+\.[^\s\/?#:.]{2,}(?::\d{1,5})?(?:[\/?#]\S*)?$/i.test(url)

            if (this.busy || url === '' || this.incomplete[source] || this.imported[source] === url) {
                return
            }

            this.imported[source] = url
            this.begin('importing')
            // A request that failed answered nothing — no error, no Try again — so the
            // address is forgotten, or the same one could never be sent again.
            this.$wire.importImage(source)
                .catch(() => { this.imported[source] = '' })
                .finally(() => this.finish())
        },
        retry() {
            this.begin('importing')
            this.$wire.retryImport().finally(() => this.finish())
        },
    }"
    {{-- An upload whose start the server never answered — a dropped connection — calls back
         nothing of $wire.upload's: without this the photo would stay "uploading" for good.
         It is taken out of Livewire's queue too, or the next one would wait behind it. --}}
    x-init="
        saved = {{ $hasPhoto ? 'true' : 'false' }}
        stopWatchingStart = $wire.$intercept('_startUpload', ({ onFailure, onError }) => {
            onFailure(() => { $wire.cancelUpload('photo'); finish() })
            onError(() => { $wire.cancelUpload('photo'); finish() })
        })
    "
    x-on:rg-studio-photo-kept.window="replacing = false; imported = { link: '', post: '' }; saved = $event.detail.saved"
    {{-- A try that failed may be made again with the same address. --}}
    x-on:rg-studio-import-failed.window="imported[$event.detail.source] = ''"
>
    <x-admin.ui.card flush title="Photo for the publication" description="Drop a file, or paste a link to an image or a post. The upload rules and checks every post's image goes through apply.">
        @if ($hasPhoto)
            <x-slot:aside>
                <x-admin.ui.badge tone="success" :dot="true">{{ $replacedPhoto !== null ? 'Replaced' : 'Saved' }}</x-admin.ui.badge>
            </x-slot:aside>
        @endif

        <div class="rg-admin-studio__progress" x-show="busy" x-cloak role="status">
            <div class="rg-admin-studio__progress-line">
                <x-admin.ui.icon name="loader" :size="15" class="rg-admin-studio__spinner" />
                <span class="rg-admin-studio__progress-text">
                    <span x-show="phase === 'uploading'">Uploading photo…</span>
                    <span x-show="phase === 'processing'">Processing photo…</span>
                    <span x-show="phase === 'importing'">Importing photo…</span>
                    <span class="rg-admin-studio__progress-name" x-show="phase !== 'importing'" x-text="name"></span>
                </span>
                <span class="rg-admin-studio__progress-value" x-show="phase === 'uploading'" x-text="`${progress}%`"></span>
            </div>
            <div class="rg-admin-studio__progress-track">
                <div
                    class="rg-admin-studio__progress-bar"
                    x-bind:class="{ 'rg-admin-studio__progress-bar--waiting': phase !== 'uploading' }"
                    x-bind:style="{ width: `${phase === 'uploading' ? progress : 100}%` }"
                ></div>
            </div>
        </div>

        {{--
            The photo: a chosen file at once while it is on its way, then the
            saved photo once it has loaded. One block throughout, the chosen
            file's image the same element all along, so nothing is drawn
            afresh as a file becomes the saved photo; the saved photo is keyed
            by itself, so a new one is. Whether it shows is the browser's to
            say, from what the server last said of the photo, so a redraw
            never hides or shows it out of turn.
        --}}
        <div
            class="rg-admin-card__body rg-admin-studio__stack"
            wire:key="studio-plan-photo"
            wire:ignore.self
            x-show="saved || previewing"
            @unless ($hasPhoto) x-cloak @endunless
        >
            <figure
                class="rg-admin-studio__preview"
                x-on:dragover.prevent="dragging = ! busy"
                x-on:dragleave.prevent="dragging = false"
                x-on:drop.prevent="send($event.dataTransfer?.files?.[0])"
            >
                {{-- The browser's own: the server never draws it again, so its address is never taken away mid-upload. --}}
                <img alt="The chosen photo" class="rg-admin-studio__preview-image" wire:key="studio-plan-photo-chosen" wire:ignore x-show="previewing" x-bind:src="preview" x-cloak />
                @if ($hasPhoto && $shownPhoto['url'] !== null)
                    <img src="{{ $shownPhoto['url'] }}" alt="Photo for the publication" class="rg-admin-studio__preview-image" wire:key="studio-plan-photo-{{ $analysisImageId }}" x-ref="kept" x-show="! previewing" />
                @elseif ($hasPhoto)
                    <span class="rg-admin-studio__preview-empty" x-show="! previewing"><x-admin.ui.icon name="image" :size="32" />Preview unavailable</span>
                @endif
                <span class="rg-admin-studio__preview-drop" x-show="dragging" x-cloak>Drop to replace the photo</span>
            </figure>
            @if ($hasPhoto)
                <div class="rg-admin-studio__photo-meta">
                    <div class="rg-admin-studio__photo-text">
                        <p class="rg-admin-studio__photo-name">{{ $shownPhoto['name'] ?? 'Photo' }}</p>
                        @if ($shownPhoto['details'] !== [])
                            <p class="rg-admin-studio__photo-details">{{ implode(' · ', $shownPhoto['details']) }}</p>
                        @endif
                        @if (isset($shownPhoto['rating']))
                            <p class="rg-admin-studio__photo-details">
                                {{-- Over the classifiers': the rating already given by an administrator is not offered again. --}}
                                @foreach (['sfw' => 'Mark SFW', 'nsfw' => 'Mark NSFW'] as $rating => $label)
                                    @unless ($shownPhoto['ratedByModerator'] && $shownPhoto['rating'] === $rating)
                                        <x-admin.ui.button size="sm" variant="ghost" x-bind:disabled="busy" wire:click="setPhotoContentRating('{{ $rating }}')" wire:loading.attr="disabled" wire:target="setPhotoContentRating" data-testid="studio-photo-rate-{{ $rating }}">{{ $label }}</x-admin.ui.button>
                                    @endunless
                                @endforeach
                            </p>
                        @endif
                    </div>
                    <x-admin.ui.button size="sm" icon="replace" x-bind:disabled="busy || replacing" x-on:click="replacing = true">Replace</x-admin.ui.button>
                    <x-admin.ui.icon-button size="sm" icon="trash-2" label="Remove from draft" x-bind:disabled="busy" wire:click="removePhoto" wire:loading.attr="disabled" wire:target="removePhoto" />
                </div>
                @if ($replacedPhoto !== null)
                    <p class="rg-admin-hint">Replaced {{ $replacedPhoto }}.{{ $analysisConfigured ? ' The analysis runs again for the new photo.' : '' }}</p>
                @endif
            @endif
        </div>

        {{--
            Where a new photo comes from: open while there is none, and on
            Replace — and out of the way while a chosen file is on its way, so
            only its preview and progress show. Keyed apart, so each case is
            drawn afresh.
        --}}
        <div
            class="rg-admin-card__body rg-admin-studio__stack rg-admin-studio__chooser"
            wire:key="studio-plan-photo-chooser-{{ $hasPhoto ? 'replace' : 'first' }}"
            x-show="{{ $hasPhoto ? 'replacing && ! previewing' : '! previewing' }}"
            @if ($hasPhoto) x-cloak @endif
        >
            {{-- One block for a new photo, as the site's own upload form has: a file, picked or dropped, or a link — no source to switch to first. --}}
            @if ($hasPhoto)
                <div class="rg-admin-studio__chooser-bar">
                    <x-admin.ui.button size="sm" x-bind:disabled="busy" x-on:click="replacing = false">Cancel</x-admin.ui.button>
                </div>
            @endif

                <div
                    class="rg-admin-studio__dropzone"
                    wire:key="studio-plan-image-upload"
                    x-bind:class="{ 'rg-admin-studio__dropzone--dragging': dragging }"
                    x-on:dragover.prevent="dragging = ! busy"
                    x-on:dragleave.prevent="dragging = false"
                    x-on:drop.prevent="send($event.dataTransfer?.files?.[0])"
                >
                    <span class="rg-admin-studio__dropzone-icon" aria-hidden="true"><x-admin.ui.icon name="image-up" :size="22" /></span>
                    <p class="rg-admin-studio__dropzone-title">Drop a photo here</p>
                    <p class="rg-admin-studio__dropzone-hint">JPEG, PNG or WebP, up to {{ $maxImageSize }}</p>
                    <x-admin.ui.button variant="primary" icon="upload" x-bind:disabled="busy" x-on:click="$refs.photo.click()" aria-describedby="rg-admin-studio-photo-note">Upload image</x-admin.ui.button>
                    <input
                        type="file"
                        id="rg-admin-studio-photo"
                        class="rg-admin-sr-only"
                        tabindex="-1"
                        aria-hidden="true"
                        accept="image/jpeg,image/png,image/webp"
                        x-ref="photo"
                        x-on:change="send($event.target.files[0]); $event.target.value = ''"
                    />
                    <p id="rg-admin-studio-photo-note" class="rg-admin-hint">Saved to this draft and analysed as soon as it is uploaded.</p>
                </div>
                @error('photo')
                    <x-admin.ui.inline-notice tone="warning" role="alert">
                        <strong>Upload failed.</strong> {{ $message }}
                        <x-slot:actions>
                            <x-admin.ui.button size="sm" x-bind:disabled="busy" x-on:click="$refs.photo.click()">Try again</x-admin.ui.button>
                        </x-slot:actions>
                    </x-admin.ui.inline-notice>
                @enderror

                <p class="rg-admin-studio__or" aria-hidden="true"><span>or paste a link</span></p>

                {{-- One field for any link: a file is taken as it is, a post or a page gives its picture. --}}
                <div class="rg-admin-studio__stack" wire:key="studio-plan-image-link">
                    <x-admin.ui.text-field
                        label="Link"
                        id="rg-admin-studio-image-url"
                        type="url"
                        icon="link"
                        :value="$imageUrl"
                        placeholder="https://www.instagram.com/p/… or https://example.com/photo.jpg"
                        hint="A link to a public post — on Instagram, X, YouTube, RedGifs, Facebook and many other sites — or straight to a JPEG, PNG or WebP file. Its picture is copied into the site's storage as soon as it is pasted; the post's source address is set on the Post step."
                        :error="$errors->first('imageUrl') ?: null"
                        autocomplete="off"
                        spellcheck="false"
                        wire:model="imageUrl"
                        x-bind:readonly="busy"
                        x-on:input.debounce.800ms="importFrom('link', $event.target.value)"
                        x-on:keydown.enter.prevent="importFrom('link', $event.target.value)"
                    />
                    <p class="rg-admin-hint" x-show="incomplete.link" x-cloak>Paste the full link, starting with https://</p>
                    @if ($detectedPlatform !== null)
                        <p class="rg-admin-hint">Detected: {{ $detectedPlatform }} post.</p>
                    @endif
                    @error('imageUrl')
                        <div><x-admin.ui.button size="sm" icon="rotate-ccw" x-bind:disabled="busy" x-on:click="retry()">Try again</x-admin.ui.button></div>
                    @enderror
                </div>
        </div>
    </x-admin.ui.card>

    <livewire:admin.studio-plan-image-analysis-card
        :plan-id="$analysisPlanId"
        :image-asset-id="$analysisImageId"
        :wire:key="'studio-plan-image-analysis-'.$analysisPlanId.'-'.($analysisImageId ?? 'none')"
    />
</div>
