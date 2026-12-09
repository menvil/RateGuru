{{--
    The Post step's media, on its Media & texts tab under the post's language and author. The plan's photo or video — previewed, with what it is and
    a cross over its corner that takes it off the draft and brings the choice
    back, as the site's own upload form has one — or, while there is none,
    where one comes from: the computer, through Upload file or dropped on the drop zone, or a
    link — to an image, a video file, or a public post — read the way the
    site's own upload form reads it. Nothing waits for Save: a file is
    uploaded, stored on the plan (a new publication's Draft made for it
    first) and analysed the moment it is chosen, and a link is imported once
    it is complete. To change it, take it off with the cross and give another.

    A video or animated GIF goes through the media queue a member's video
    takes: processed into its renditions and poster, rated SFW or NSFW, and
    its poster analysed. Under the media's name and size, one line says
    whether it is rated SFW or NSFW and by whom, or why not yet — the
    classifiers still to answer, failed, or none configured on this server —
    over Mark SFW and Mark NSFW, a moderator's word. Meanwhile the card shows it on its way — the chosen
    file's own frame, or the still of the page a link was to — and draws
    itself again every few seconds until it is ready to play, or failed.

    The browser's half: the preview of a chosen file at once — a video's
    frame from where its poster will be taken, a tenth of the way in and at
    most three seconds, as the upload form shows it — in place of where
    photos come from until the upload is over, the upload's progress —
    Uploading photo…, then Processing photo… while the server stores it — and
    an import's, announced as `rg-studio-photo-phase` to the analysis card
    beside it and to Continue. The chosen file stays shown until the photo
    the server kept has loaded in its place, so the photo never blinks out.
    One photo at a time: nothing new is taken while one is on its way. A link
    is sent only once it is a whole address, after typing has paused, and
    never twice running — the server says what was kept, and the browser
    forgets what it sent once a photo is kept or removed.

    At the card's foot, What the model sees: the saved photo's analysis
    (StudioPlanImageAnalysisCard), folded to one line, drawn afresh for every
    photo so it is always about the one shown. Media kept here goes on to its
    post's texts and thread once its analysis is written (Generate post, in
    the Post text card under it).
--}}
@php
    $hasPhoto = $shownPhoto !== null;
@endphp
<div
    class="rg-admin-studio__media"
    x-data="{
        phase: '',
        progress: 0,
        name: '',
        // The chosen file's address, kept until another is chosen — an image losing it would blank before it hides.
        preview: null,
        // What was chosen: a photo, or a video or GIF the media queue takes.
        kind: 'photo',
        previewing: false,
        // A video refused before a byte is sent — too long or too large — as the upload form refuses one.
        refusal: '',
        maxVideoSeconds: @js($maxVideoSeconds),
        maxVideoBytes: @js((int) config('uploads.videos.max_kilobytes') * 1024),
        // Whether the plan has a saved photo, as the server last said.
        saved: false,
        dragging: false,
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
        finish(ok = true) {
            this.progress = 0
            this.begin('')

            // The photo the server kept may still be loading: the chosen file stays in its place until it has.
            const kept = this.$refs.kept

            // A video the server kept and is processing has nothing to play yet: its chosen frame stays
            // until it has. One the server refused — too long, not a video — is gone: the choice comes back
            // with what was wrong, and nothing is left showing that cannot be removed.
            if (ok && this.previewing && this.kind === 'video' && ! kept && this.$root.querySelector('[data-testid=studio-plan-video-processing]')) {
                return
            }

            if (! this.previewing || ! kept || kept.tagName !== 'IMG' || kept.complete) {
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

            this.refusal = ''
            this.name = file.name
            // A video or GIF by what the browser says it is, as the upload form tells one.
            this.kind = file.type.startsWith('video/') || file.type === 'image/gif' || file.type === 'application/mp4' ? 'video' : 'photo'

            if (this.kind === 'video' && file.size > this.maxVideoBytes) {
                this.refusal = @js('Choose a video of '.$maxVideoSize.' or less.')

                return
            }

            // A clip's length is known from its metadata before a byte is sent: one too long is refused
            // here, as the upload form refuses it, rather than after a long upload.
            if (this.kind === 'video' && file.type !== 'image/gif') {
                const probe = document.createElement('video')
                const source = URL.createObjectURL(file)
                probe.preload = 'metadata'
                probe.onloadedmetadata = () => {
                    URL.revokeObjectURL(source)

                    if (Number.isFinite(probe.duration) && probe.duration > this.maxVideoSeconds + 0.5) {
                        this.refusal = @js('This video is longer than '.$maxVideoSeconds.' seconds.')

                        return
                    }

                    this.upload(file)
                }
                probe.onerror = () => { URL.revokeObjectURL(source); this.upload(file) }
                probe.src = source

                return
            }

            this.upload(file)
        },
        upload(file) {
            if (this.busy) {
                return
            }

            this.preview = URL.createObjectURL(file)

            // A video shows its own frame from where its poster will be taken; a GIF shows as itself.
            if (this.kind === 'video' && file.type !== 'image/gif') {
                const source = this.preview
                this.preview = null
                this.frameOf(source).then((frame) => { this.preview = frame })
            }

            this.previewing = true
            this.begin('uploading')
            this.$wire.upload('photo', file, () => this.$nextTick(() => this.finish(true)), () => this.finish(false), (event) => {
                this.progress = event.detail.progress

                if (this.progress >= 100 && this.phase === 'uploading') {
                    this.begin('processing')
                }
            }, () => this.finish())
        },
        // A frame of a chosen video, a tenth of the way in and at most three seconds — where the
        // server takes the poster — as a picture's address; null when the browser cannot play it.
        frameOf(source) {
            return new Promise((resolve) => {
                const video = document.createElement('video')
                const done = (frame) => { URL.revokeObjectURL(source); video.removeAttribute('src'); resolve(frame) }
                video.muted = true
                video.playsInline = true
                video.preload = 'auto'
                video.addEventListener('loadedmetadata', () => { video.currentTime = Math.min(3, (video.duration || 0) / 10) }, { once: true })
                video.addEventListener('seeked', () => {
                    try {
                        const canvas = document.createElement('canvas')
                        canvas.width = video.videoWidth
                        canvas.height = video.videoHeight
                        canvas.getContext('2d').drawImage(video, 0, 0)
                        done(canvas.toDataURL('image/jpeg', 0.85))
                    } catch (error) {
                        done(null)
                    }
                }, { once: true })
                video.addEventListener('error', () => done(null), { once: true })
                video.src = source
            })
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
    x-on:rg-studio-photo-kept.window="imported = { link: '', post: '' }; saved = $event.detail.saved; if (! saved) previewing = false"
    {{-- A try that failed may be made again with the same address. --}}
    x-on:rg-studio-import-failed.window="imported[$event.detail.source] = ''"
>
    <x-admin.ui.card flush title="Photo or video for the publication" description="Drop a file, or paste a link to an image, a video or a post. The upload rules and checks every post's media goes through apply.">
        @if ($hasPhoto)
            <x-slot:aside>
                <x-admin.ui.badge tone="success" :dot="true">{{ $replacedPhoto !== null ? 'Replaced' : 'Saved' }}</x-admin.ui.badge>
            </x-slot:aside>
        @endif

        <div class="rg-admin-studio__progress" x-show="busy" x-cloak role="status">
            <div class="rg-admin-studio__progress-line">
                <x-admin.ui.icon name="loader" :size="15" class="rg-admin-studio__spinner" />
                <span class="rg-admin-studio__progress-text">
                    <span x-show="phase === 'uploading'" x-text="kind === 'video' ? 'Uploading video…' : 'Uploading photo…'">Uploading photo…</span>
                    <span x-show="phase === 'processing'" x-text="kind === 'video' ? 'Checking video…' : 'Processing photo…'">Processing photo…</span>
                    <span x-show="phase === 'importing'">Importing from the link…</span>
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
            {{--
                A video on its way is drawn again every few seconds until processing settles it —
                from the frame, which stays on screen while the chosen file's own frame is shown in
                its place, and only while the step is on screen.
            --}}
            <figure class="rg-admin-studio__preview" @if ($hasPhoto && $shownPhoto['status'] === 'processing') wire:poll.5s.visible="refreshPhoto" data-testid="studio-plan-video-poll" @endif>
                {{-- The browser's own: the server never draws it again, so its address is never taken away mid-upload. --}}
                <img alt="The chosen file" class="rg-admin-studio__preview-image" wire:key="studio-plan-photo-chosen" wire:ignore x-show="previewing && preview" x-bind:src="preview" x-cloak />
                <span class="rg-admin-studio__preview-empty" wire:key="studio-plan-photo-chosen-video" wire:ignore x-show="previewing && ! preview" x-cloak><x-admin.ui.icon name="play" :size="32" /><span x-text="name"></span></span>
                @if ($hasPhoto && $shownPhoto['video'] !== null)
                    <video src="{{ $shownPhoto['video']['src'] }}" @if ($shownPhoto['video']['poster'] !== null) poster="{{ $shownPhoto['video']['poster'] }}" @endif controls playsinline muted preload="metadata" class="rg-admin-studio__preview-image rg-admin-studio__preview-video" wire:key="studio-plan-video-{{ $analysisImageId }}" x-ref="kept" x-show="! previewing" x-init="previewing = false" data-testid="studio-plan-video"></video>
                @elseif ($hasPhoto && $shownPhoto['status'] === 'processing')
                    {{-- On its way: drawn again until processing settles it (the frame's poll). --}}
                    <span class="rg-admin-studio__preview-processing" wire:key="studio-plan-video-processing-{{ $analysisImageId }}" x-show="! previewing" data-testid="studio-plan-video-processing">
                        @if ($shownPhoto['still'] !== null)
                            <img src="{{ $shownPhoto['still'] }}" alt="The linked video's still" class="rg-admin-studio__preview-image" referrerpolicy="no-referrer" x-on:error="$el.remove()" />
                        @endif
                        <span class="rg-admin-studio__preview-status"><x-admin.ui.icon name="loader" :size="15" class="rg-admin-studio__spinner" /> Processing the video. It plays here once it is ready.</span>
                    </span>
                @elseif ($hasPhoto && $shownPhoto['status'] === 'failed')
                    {{-- Failed while its chosen frame was still shown: the frame goes, and the failure shows. --}}
                    <span class="rg-admin-studio__preview-empty" x-show="! previewing" x-init="previewing = false" data-testid="studio-plan-video-failed"><x-admin.ui.icon name="play" :size="32" />The video couldn’t be processed. Replace it with another file or link.</span>
                @elseif ($hasPhoto && $shownPhoto['url'] !== null)
                    <img src="{{ $shownPhoto['url'] }}" alt="Photo for the publication" class="rg-admin-studio__preview-image" wire:key="studio-plan-photo-{{ $analysisImageId }}" x-ref="kept" x-show="! previewing" />
                @elseif ($hasPhoto)
                    <span class="rg-admin-studio__preview-empty" x-show="! previewing"><x-admin.ui.icon name="image" :size="32" />Preview unavailable</span>
                @endif
                @if ($hasPhoto)
                    {{-- One way to change it, as the upload form has: take it off, and the choice is back. --}}
                    <span class="rg-admin-studio__preview-clear">
                        <x-admin.ui.icon-button size="sm" icon="x" label="Remove from draft" x-bind:disabled="busy" wire:click="removePhoto" wire:loading.attr="disabled" wire:target="removePhoto" data-testid="studio-plan-media-remove" />
                    </span>
                @endif
            </figure>
            @if ($hasPhoto)
                <div class="rg-admin-studio__photo-meta">
                    <div class="rg-admin-studio__photo-text">
                        <p class="rg-admin-studio__photo-name">{{ $shownPhoto['name'] ?? ($shownPhoto['kind'] === 'photo' ? 'Photo' : 'Video') }}</p>
                        @if ($shownPhoto['details'] !== [])
                            <p class="rg-admin-studio__photo-details">{{ implode(' · ', $shownPhoto['details']) }}</p>
                        @endif
                        @if ($shownPhoto['ratingStatus'] !== null)
                            {{--
                                Whether it is rated SFW or NSFW, and by whom — or why not yet (MediaRatingStatusQuery). While the
                                classifiers are still to answer it is read again every few seconds, on screen only.
                            --}}
                            @php($rated = \App\Enums\ContentRating::tryFrom($shownPhoto['rating'])?->label() ?? '')
                            <p
                                @class(['rg-admin-studio__rating-status', 'rg-admin-studio__rating-status--warning' => $shownPhoto['ratingStatus'] === 'failed'])
                                role="status"
                                data-testid="studio-photo-rating"
                                data-rating-status="{{ $shownPhoto['ratingStatus'] }}"
                                @if ($shownPhoto['ratingStatus'] === 'checking' && $shownPhoto['status'] !== 'processing') wire:poll.5s.visible="refreshPhoto" @endif
                            >
                                @switch($shownPhoto['ratingStatus'])
                                    @case('moderator')
                                        <x-admin.ui.icon name="user" :size="12" />{{ $rated }} · set by a moderator
                                        @break
                                    @case('automatic')
                                        <x-admin.ui.icon name="circle-check" :size="12" />{{ $rated }} · rated automatically
                                        @break
                                    @case('waiting')
                                        <x-admin.ui.icon name="clock" :size="12" />Checked for SFW once it is processed
                                        @break
                                    @case('checking')
                                        <x-admin.ui.icon name="loader" :size="12" class="rg-admin-studio__spinner" />Checking whether it is SFW…
                                        @break
                                    @case('failed')
                                        <x-admin.ui.icon name="circle-alert" :size="12" />Not rated: the automatic check failed — choose by hand
                                        @break
                                    @case('undecided')
                                        <x-admin.ui.icon name="circle-alert" :size="12" />Not rated: the classifiers on this server only record their answers — choose by hand
                                        @break
                                    @default
                                        <x-admin.ui.icon name="circle-alert" :size="12" />Not checked: no classifier is configured on this server — choose by hand
                                @endswitch
                            </p>
                        @endif
                        <p class="rg-admin-studio__photo-details">
                            <x-admin.content-rating-choices
                                :rating="$shownPhoto['rating']"
                                :by-moderator="$shownPhoto['ratedByModerator']"
                                :call="fn (string $rating): string => 'setPhotoContentRating(\''.$rating.'\', '.$analysisImageId.')'"
                                testid="studio-photo-rate"
                                x-bind:disabled="busy"
                                wire:target="setPhotoContentRating"
                            />
                        </p>
                    </div>
                </div>
                @if ($replacedPhoto !== null)
                    <p class="rg-admin-hint">Replaced {{ $replacedPhoto }}.{{ $analysisConfigured ? ($shownPhoto['kind'] === 'photo' ? ' The analysis runs again for the new photo.' : ' The analysis runs again once the new video is processed.') : '' }}</p>
                @endif
            @endif
        </div>

        {{--
            Where a photo or video comes from: open while there is none, and
            out of the way while a chosen file is on its way, so only its
            preview and progress show.
        --}}
        @unless ($hasPhoto)
        <div
            class="rg-admin-card__body rg-admin-studio__stack rg-admin-studio__chooser"
            wire:key="studio-plan-photo-chooser"
            x-show="! previewing"
        >
            {{-- One block, as the site's own upload form has: a file, picked or dropped, or a link — no source to switch to first. --}}

                <div
                    class="rg-admin-studio__dropzone"
                    wire:key="studio-plan-image-upload"
                    x-bind:class="{ 'rg-admin-studio__dropzone--dragging': dragging }"
                    x-on:dragover.prevent="dragging = ! busy"
                    x-on:dragleave.prevent="dragging = false"
                    x-on:drop.prevent="send($event.dataTransfer?.files?.[0])"
                >
                    <span class="rg-admin-studio__dropzone-icon" aria-hidden="true"><x-admin.ui.icon name="image-up" :size="22" /></span>
                    <p class="rg-admin-studio__dropzone-title">Drop a photo or video here</p>
                    <p class="rg-admin-studio__dropzone-hint">JPEG, PNG or WebP, up to {{ $maxImageSize }} · MP4, MOV, WebM or GIF, up to {{ $maxVideoSize }} and {{ $maxVideoSeconds }} seconds</p>
                    <x-admin.ui.button variant="primary" icon="upload" x-bind:disabled="busy" x-on:click="$refs.photo.click()" aria-describedby="rg-admin-studio-photo-note">Upload file</x-admin.ui.button>
                    <input
                        type="file"
                        id="rg-admin-studio-photo"
                        class="rg-admin-sr-only"
                        tabindex="-1"
                        aria-hidden="true"
                        accept="image/jpeg,image/png,image/webp,{{ implode(',', config('uploads.videos.mimetypes')) }}"
                        x-ref="photo"
                        x-on:change="send($event.target.files[0]); $event.target.value = ''"
                    />
                    <p id="rg-admin-studio-photo-note" class="rg-admin-hint">Saved to this draft as soon as it is uploaded. With Content Studio AI on, its post is written at once — a video’s once it is processed: its analysis, titles and descriptions, then its thread, unless the discussion already has comments, which are never replaced unasked.</p>
                </div>
                <div x-show="refusal" x-cloak data-testid="studio-plan-media-refusal">
                    <x-admin.ui.inline-notice tone="warning" role="alert">
                        <strong>Upload failed.</strong> <span x-text="refusal"></span>
                        <x-slot:actions>
                            <x-admin.ui.button size="sm" x-bind:disabled="busy" x-on:click="$refs.photo.click()">Choose another file</x-admin.ui.button>
                        </x-slot:actions>
                    </x-admin.ui.inline-notice>
                </div>
                @error('photo')
                    <x-admin.ui.inline-notice tone="warning" role="alert" data-testid="studio-plan-photo-error">
                        <strong>Upload failed.</strong> {{ $message }}
                        <x-slot:actions>
                            <x-admin.ui.button size="sm" x-bind:disabled="busy" x-on:click="$refs.photo.click()">Try again</x-admin.ui.button>
                        </x-slot:actions>
                    </x-admin.ui.inline-notice>
                @enderror

                <p class="rg-admin-studio__or" aria-hidden="true"><span>or paste a link</span></p>

                {{-- One field for any link, read as the upload form reads it: a file is taken as it is, a post or a page gives its video or its picture. --}}
                <div class="rg-admin-studio__stack" wire:key="studio-plan-image-link">
                    <x-admin.ui.text-field
                        label="Link"
                        id="rg-admin-studio-image-url"
                        type="url"
                        icon="link"
                        :value="$imageUrl"
                        placeholder="https://www.redgifs.com/watch/… or https://example.com/photo.jpg"
                        hint="A link to a public post — on Instagram, X, RedGifs, Facebook and many other sites — or straight to an image, video or GIF file. Its video, or its picture, is copied into the site's storage as soon as it is pasted; the post's source address is set apart, under Post text."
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
        @endunless

        {{-- What the model sees: the analysis of the saved media, folded to one line at the card's foot. --}}
        <livewire:admin.studio-plan-image-analysis-card
            :plan-id="$analysisPlanId"
            :image-asset-id="$analysisImageId"
            :wire:key="'studio-plan-image-analysis-'.$analysisPlanId.'-'.($analysisImageId ?? 'none')"
        />
    </x-admin.ui.card>
</div>
