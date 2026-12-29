@inject('settingsManager', \App\Support\Settings\ProjectSettingsManager::class)
@php $uploadSettings = $settingsManager->current(); @endphp
<div data-testid="upload-post-form">
    <h2 class="sr-only">{{ $uploadSettings->uploadCtaLabel() }}</h2>

    @if (! $opened)
        {{-- Not opened yet on this page: the form is drawn when it is (UploadPostForm::$opened). --}}
        <div class="space-y-4" data-testid="upload-post-form-loading">
            <x-ui.skeleton shape="block" height="h-10" />
            <x-ui.skeleton shape="block" height="h-40" />
            <x-ui.skeleton shape="block" height="h-10" />
        </div>
    @elseif ($needsConfirmation)
        {{-- No form to fill in for nothing: an account that has not confirmed its address may not post yet. --}}
        <p role="status" data-testid="upload-confirmation-required" class="rounded-rgCard border border-rg-border bg-rg-surface px-5 py-4 text-sm text-rg-text">
            {{ __('ui.account_confirmation.required') }}
        </p>
    @else
    {{-- novalidate: a hidden address field the browser found wrong would stop the form without
         a word; the server checks every field and says what is wrong. --}}
    <form
        wire:submit.prevent="submit"
        {{-- Held back while the file is uploading or the link being read — Enter in a field too —
             before Livewire takes the submission. --}}
        x-on:submit.capture="if (formBusy) { $event.preventDefault(); $event.stopImmediatePropagation(); }"
        novalidate
        data-testid="upload-form"
        class="space-y-4"
        x-data="{
            {{-- Which the post's picture comes from — a file or a link — set by whichever was given last:
                 one block takes both, and giving one lets the other go. --}}
            imageTab: @if($importedImageUrl) 'url' @else 'file' @endif,
            previewUrl: null,
            previewIsVideo: false,
            {{-- A chosen video's frame from where its poster will be taken, and its length, shown
                 before a byte is sent. --}}
            posterUrl: null,
            duration: null,
            {{-- A link changed and not read yet: from the first keystroke its old preview and old
                 error go and "Reading the link…" shows, until the answer for the latest link is in. --}}
            linkReading: false,
            linkAsk: 0,
            {{-- A file chosen and not yet up: from the pick — its length still being read — until its
                 upload has finished, failed or been let go. --}}
            sending: false,
            {{-- Whether the form may be posted now: nothing still on its way. --}}
            get formBusy() {
                return this.sending || this.uploadProgress !== null || this.linkReading;
            },
            fileName: null,
            mediaError: null,
            uploadProgress: null,
            maxVideoSeconds: @js((int) config('uploads.videos.max_duration_seconds')),
            maxVideoBytes: @js((int) config('uploads.videos.max_upload_kilobytes') * 1024),
            tagOpen: false,
            {{-- Which pick is current: every reset moves it on, so what an earlier pick still
                 had on its way — a video's metadata, a preview, its upload — lands nowhere. --}}
            pick: 0,
            {{-- A file chosen: only its preview shows, with Remove, until it is removed. --}}
            get chosenFile() {
                return this.imageTab === 'file' && this.fileName !== null;
            },
            clearMedia() {
                this.pick++;
                if (this.previewIsVideo && this.previewUrl) URL.revokeObjectURL(this.previewUrl);
                this.previewUrl = null;
                this.previewIsVideo = false;
                this.posterUrl = null;
                this.duration = null;
                this.fileName = null;
                this.uploadProgress = null;
                this.sending = false;
            },
            {{-- Remove: whatever was given — a file or a link — goes, here and on the server, and the
                 choice of a file or a link is back. --}}
            removeMedia() {
                this.clearMedia();
                this.mediaError = null;
                if (this.$refs.image) this.$refs.image.value = '';
                this.forgetFiles();
                this.imageTab = 'file';
                this.linkAsk++;
                this.linkReading = false;
                this.$wire.forgetMedia();
                const link = this.$root.querySelector('[data-testid=upload-image-url-input]');
                if (link) link.value = '';
            },
            {{-- Both fields let go of what they held, here and on the server, before anything else:
                 what is shown is then what is posted, also when the new file is refused. --}}
            forgetFiles() {
                this.$wire.cancelUpload('image');
                this.$wire.cancelUpload('video');
                this.$wire.set('image', null, false);
                this.$wire.set('video', null, false);
            },
            {{-- A file given: the link lets go, here and on the server, so what is shown is what is posted. --}}
            useFile() {
                this.imageTab = 'file';
                this.$wire.importedImageUrl = null;
                this.$wire.set('linkPreview', null, false);
            },
            {{-- The link read as it was when typing paused: an earlier answer arriving after a later
                 link was asked for leaves "Reading the link…" up. --}}
            readLink(value) {
                const ask = this.linkAsk;
                this.$wire.previewLink(value).finally(() => { if (ask === this.linkAsk) this.linkReading = false; });
            },
            {{-- A link given: the file lets go — one still on its way too, or it would be posted instead. --}}
            useLink() {
                if (this.imageTab === 'url') return;
                this.imageTab = 'url';
                this.clearMedia();
                this.mediaError = null;
                if (this.$refs.image) this.$refs.image.value = '';
                this.forgetFiles();
            },
            {{-- A video or animated GIF goes to $video, anything else to $image. Some systems give
                 a clip no type at all; its name decides then. --}}
            pickMedia(file) {
                this.mediaError = null;
                this.clearMedia();
                this.forgetFiles();
                if (!file) return;
                {{-- What the server said of the file before goes with it. --}}
                this.$wire.forgetMediaErrors();
                this.useFile();
                const pick = this.pick;
                const current = () => pick === this.pick;
                const isVideo = file.type.startsWith('video/') || file.type === 'image/gif' || file.type === 'application/mp4'
                    || (file.type === '' && /\.(mp4|m4v|mov|webm|gif)$/i.test(file.name));
                const field = isVideo ? 'video' : 'image';
                if (isVideo && file.size > this.maxVideoBytes) {
                    this.mediaError = @js(__('ui.upload.error_video_too_large', ['megabytes' => \App\Support\Locale\LocalNumber::format(intdiv((int) config('uploads.videos.max_upload_kilobytes'), 1024))]));
                    this.$refs.image.value = '';
                    this.fileName = null;
                    return;
                }
                this.fileName = file.name;
                this.sending = true;
                {{-- Sent once per pick, whatever calls for it — the clip's metadata, or the probe failing
                     after it — so no second upload of the same file outlives the first. --}}
                let sent = false;
                const send = () => {
                    if (!current() || sent) return;
                    sent = true;
                    this.uploadProgress = 0;
                    const done = () => { if (current()) { this.uploadProgress = null; this.sending = false; } };
                    this.$wire.upload(field, file,
                        done,
                        {{-- Said once, by the field's own error, which the server adds for an upload that failed. --}}
                        () => { if (!current()) return; done(); this.$wire.set(field, null, false); },
                        (event) => { if (current()) this.uploadProgress = event.detail.progress; },
                        done,
                    );
                };
                if (isVideo && !/gif$/i.test(file.type || file.name)) {
                    this.previewIsVideo = true;
                    this.previewUrl = URL.createObjectURL(file);
                    {{-- Its length is known from the metadata before a byte is sent, so a clip that is
                         too long is refused here rather than after a long upload. Then a frame is taken
                         from where the server takes the poster — a tenth of the way in, at most three
                         seconds — to show while the clip itself loads. --}}
                    const probe = document.createElement('video');
                    probe.preload = 'auto';
                    probe.muted = true;
                    probe.onloadedmetadata = () => {
                        if (!current()) return;
                        if (Number.isFinite(probe.duration) && probe.duration > this.maxVideoSeconds + 0.5) {
                            this.mediaError = @js(__('ui.upload.error_video_too_long', ['seconds' => \App\Support\Locale\LocalNumber::format((int) config('uploads.videos.max_duration_seconds'))]));
                            this.clearMedia();
                            this.$refs.image.value = '';
                            return;
                        }
                        if (Number.isFinite(probe.duration)) {
                            const seconds = Math.round(probe.duration);
                            this.duration = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
                            probe.currentTime = Math.min(3, probe.duration / 10);
                        }
                        send();
                    };
                    probe.onseeked = () => {
                        if (!current()) return;
                        try {
                            const canvas = document.createElement('canvas');
                            canvas.width = probe.videoWidth;
                            canvas.height = probe.videoHeight;
                            canvas.getContext('2d').drawImage(probe, 0, 0);
                            this.posterUrl = canvas.toDataURL('image/jpeg', 0.85);
                        } catch (error) {
                            {{-- No frame: the clip shows as it plays. --}}
                        }
                    };
                    probe.onerror = send;
                    probe.src = this.previewUrl;
                    return;
                }
                const reader = new FileReader();
                reader.onload = e => { if (current()) this.previewUrl = e.target.result; };
                reader.readAsDataURL(file);
                send();
            },
            initTagOpen() {
                this.$watch('tagOpen', v => {
                    if (v) this.$nextTick(() => this.$refs.tagInput?.focus());
                });
            }
        }"
        x-init="initTagOpen()"
        x-on:mousedown.window="
            !$refs.tagBox?.contains($event.target) && (tagOpen = false)
        "
        x-on:keydown.escape.window.capture="
            if (tagOpen) { $event.stopImmediatePropagation(); tagOpen = false; }
        "
        x-on:upload-modal-opened.window="
            clearMedia();
            {{-- An upload still on its way from before would land in the fresh form. --}}
            $wire.cancelUpload('image');
            $wire.cancelUpload('video');
            mediaError = null;
            imageTab = 'file';
            tagOpen = false;
            if ($refs.image) $refs.image.value = '';
        "
    >

        {{-- Title --}}
        <div>
            <x-input-label for="title" :value="__('ui.upload.title')" />
            <x-ui.input
                id="title"
                name="title"
                dir="auto"
                wire:model.defer="title"
                :placeholder="__('ui.upload.title_placeholder')"
                class="mt-1"
            />
            <div data-testid="field-error-title" class="mt-1">
                <x-input-error :messages="$errors->get('title')" />
            </div>
        </div>

        {{-- Description --}}
        <div>
            <x-input-label for="description" :value="__('ui.upload.description')" />
            <x-ui.textarea
                id="description"
                name="description"
                dir="auto"
                wire:model.defer="description"
                rows="3"
                :placeholder="__('ui.upload.description_placeholder')"
                class="mt-1"
            />
            <div data-testid="field-error-description" class="mt-1">
                <x-input-error :messages="$errors->get('description')" />
            </div>
        </div>

        {{-- The post's picture, GIF or video: one framed field takes a file — picked or dropped — or a
             link, with no tabs to switch between. Once one is given, its preview shows at the top with
             Remove, and the other way goes: a file chosen shows its preview alone; a link keeps its
             field below its preview, where another link replaces it. Remove brings the choice back. --}}
        <div data-testid="upload-media-input">
            <x-input-label :value="__('ui.upload.image')" />

            <div class="mt-1 rounded-rgCard border border-rg-border bg-rg-card2 p-3" data-testid="upload-media-field">
            {{-- The chosen file's preview: a picture or a GIF as itself, a video playing with its frame
                 and length — before a byte is sent. --}}
            <div x-show="chosenFile" x-cloak class="relative" data-testid="upload-media-preview">
                <template x-if="previewUrl && !previewIsVideo">
                    <img :src="previewUrl" alt="{{ __('ui.upload.selected_image_alt') }}" decoding="async" class="max-h-56 w-full rounded-rgMedia object-contain" />
                </template>

                <template x-if="previewIsVideo">
                    <div class="relative">
                        <video :src="previewUrl" :poster="posterUrl" muted playsinline autoplay loop aria-label="{{ __('ui.upload.selected_video_label') }}" data-testid="upload-video-preview" class="max-h-56 w-full rounded-rgMedia bg-rg-card object-contain"></video>
                        <span x-show="duration" x-text="duration" data-testid="upload-video-duration" class="pointer-events-none absolute bottom-2 inset-s-2 inline-flex items-center gap-1 rounded-rgPill border border-rg-border2 bg-rg-card/95 px-2 py-0.5 text-xs font-semibold text-rg-text"></span>
                    </div>
                </template>

                <x-ui.media-remove-button x-on:click="removeMedia()" data-testid="upload-media-remove" />

                <p x-text="fileName" class="mt-2 truncate text-xs text-rg-muted"></p>

                <div x-show="uploadProgress !== null" x-cloak class="mt-2 w-full" data-testid="upload-progress">
                    <div class="h-1.5 w-full overflow-hidden rounded-rgPill bg-rg-border">
                        <div class="h-full bg-rg-accent transition-all" :style="`width: ${uploadProgress ?? 0}%`"></div>
                    </div>
                    <p class="mt-1 text-xs text-rg-muted" x-text="@js(__('ui.upload.uploading_progress', ['percent' => '__P__'])).replace('__P__', uploadProgress ?? 0)"></p>
                </div>
            </div>

            {{-- A file --}}
            <div>
                <label
                    for="image"
                    x-show="!chosenFile && imageTab !== 'url'"
                    class="flex cursor-pointer flex-col items-center justify-center rounded-rgCard border border-dashed border-rg-border2 bg-rg-card px-4 py-6 text-center transition hover:border-rg-accentBorder"
                    data-testid="upload-image-dropzone"
                    x-on:dragover.prevent
                    x-on:drop.prevent="
                        const file = $event.dataTransfer.files[0];
                        if (!file) return;
                        $refs.image.files = $event.dataTransfer.files;
                        $refs.image.dispatchEvent(new Event('change', { bubbles: true }));
                    "
                >
                    <input
                        id="image"
                        name="image"
                        type="file"
                        accept="image/*,{{ implode(',', config('uploads.videos.mimetypes')) }}"
                        x-ref="image"
                        class="sr-only"
                        x-on:change="pickMedia($event.target.files[0])"
                    />

                    <div class="flex flex-col items-center gap-2">
                        <span class="grid size-10 place-items-center rounded-rgPill border border-rg-border2 bg-rg-card text-rg-muted">
                            <x-ui.icon name="upload" class="size-5" />
                        </span>
                        <div>
                            <p class="text-sm font-semibold text-rg-text">{{ __('ui.upload.image_drop_text') }}</p>
                            <p class="mt-1 text-xs text-rg-muted" data-testid="upload-image-hint">{{ __('ui.upload.image_drop_hint', \App\Support\Media\UploadRefusals::imageLimits()) }}</p>
                            <p class="mt-1 text-xs text-rg-muted" data-testid="upload-video-hint">{{ __('ui.upload.media_drop_hint_video', ['seconds' => \App\Support\Locale\LocalNumber::format((int) config('uploads.videos.max_duration_seconds')), 'megabytes' => \App\Support\Locale\LocalNumber::format(intdiv((int) config('uploads.videos.max_upload_kilobytes'), 1024))]) }}</p>
                        </div>
                        <span class="mt-1 inline-flex h-9 items-center rounded-rgControl border border-rg-border2 bg-rg-card px-4 text-[13px] font-semibold text-rg-text">
                            {{ __('ui.upload.image_browse') }}
                        </span>
                    </div>
                </label>

                <p x-show="mediaError" x-cloak x-text="mediaError" role="alert" data-testid="upload-media-error" class="mt-1 text-sm text-rg-dangerText"></p>
                {{-- What the server said of the file: in the frame, once, never beside a message of the browser's own. --}}
                <div data-testid="field-error-image" class="mt-1" x-show="!mediaError">
                    <x-input-error :messages="$errors->get('image')" />
                </div>
                <div data-testid="field-error-video" class="mt-1" x-show="!mediaError">
                    <x-input-error :messages="$errors->get('video')" />
                </div>
            </div>

            {{-- Or a link: its preview above it once read, where another link replaces it. --}}
            @if($uploadSettings->featureFlag('allow_url_imports'))
            <div class="space-y-2" x-show="!chosenFile" x-bind:class="imageTab === 'url' ? '' : 'mt-3'">
                <p x-show="imageTab !== 'url'" class="flex items-center gap-3 text-sm font-semibold text-rg-text" aria-hidden="true" data-testid="upload-or-paste-link">
                    <span class="h-px flex-1 bg-rg-border"></span>
                    {{ __('ui.upload.or_paste_link') }}
                    <span class="h-px flex-1 bg-rg-border"></span>
                </p>
                {{-- What the link would post, read as it is pasted: its picture, its GIF as itself, or its
                     video's still and length. A still the site does not let another page show is simply
                     left out, and the video is still said to be one. --}}
                @if($linkPreview)
                    <div x-show="imageTab === 'url' && !linkReading" x-data="{ length: null, playable: true, stillFailed: false }" data-testid="upload-link-preview" class="relative overflow-hidden rounded-rgMedia border border-rg-border bg-rg-card">
                        @if($linkPreview['play'] ?? null)
                            {{-- A video file's own address plays as it is, as a video chosen from the computer does,
                                 its length read from it. A site that will not let another page play it — X's video
                                 host refuses a page of another site — leaves its still in its place, or the label
                                 alone: the preview never blinks out. --}}
                            <video x-show="playable" src="{{ $linkPreview['play'] }}" @if($linkPreview['image']) poster="{{ $linkPreview['image'] }}" @endif muted playsinline autoplay loop preload="metadata" aria-label="{{ __('ui.upload.link_preview_video') }}" data-testid="upload-link-video" class="max-h-56 w-full bg-rg-card object-contain"
                                x-on:loadedmetadata="if (Number.isFinite($el.duration)) { const s = Math.round($el.duration); length = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); }"
                                x-on:error="playable = false"></video>
                            @if($linkPreview['image'])
                                <img x-show="!playable && !stillFailed" x-cloak src="{{ $linkPreview['image'] }}" alt="{{ __('ui.upload.url_image_alt') }}" decoding="async" referrerpolicy="no-referrer" x-on:error="stillFailed = true" data-testid="upload-link-video-still" class="max-h-56 w-full object-contain" />
                            @endif
                        @elseif($linkPreview['image'])
                            <img x-show="!stillFailed" src="{{ $linkPreview['image'] }}" alt="{{ __('ui.upload.url_image_alt') }}" decoding="async" referrerpolicy="no-referrer" x-on:error="stillFailed = true" class="max-h-56 w-full object-contain" />
                        @endif
                        @if($linkPreview['video'])
                            {{-- A video with nothing of it to show — no still, or one that would not load, and
                                 nothing to play — still looks like one: a frame with its play mark, its length
                                 under it, so the author sees the link was read and the video will be taken. --}}
                            @php
                                // When nothing else shows: no still and nothing to play; a still that would not load;
                                // a video the site would not play, and its still, if any, not loading either.
                                $placeholderShows = match (true) {
                                    ! ($linkPreview['play'] ?? null) && ! $linkPreview['image'] => null,
                                    ! ($linkPreview['play'] ?? null) => 'stillFailed',
                                    ! $linkPreview['image'] => '!playable',
                                    default => '!playable && stillFailed',
                                };
                            @endphp
                            <div
                                @if($placeholderShows !== null) x-show="{{ $placeholderShows }}" x-cloak @endif
                                data-testid="upload-link-video-placeholder"
                                class="flex aspect-video w-full flex-col items-center justify-center gap-3 bg-rg-card2 px-4 text-center"
                            >
                                <span class="grid size-12 place-items-center rounded-rgPill border border-rg-border2 bg-rg-card text-rg-text">
                                    <x-ui.icon name="play" class="size-5" />
                                </span>
                                <p class="text-sm text-rg-muted">{{ __('ui.upload.link_preview_video_taken') }}</p>
                            </div>
                        @endif
                        @if($linkPreview['video'])
                            <p class="flex items-center gap-2 px-3 py-2 text-sm text-rg-text" data-testid="upload-link-preview-video">
                                <x-ui.icon name="play" class="size-4" />
                                <span>{{ __('ui.upload.link_preview_video') }}@if($linkPreview['duration']) · {{ $linkPreview['duration'] }}@else<span x-show="length" x-text="' · ' + length"></span>@endif</span>
                            </p>
                        @endif
                        <x-ui.media-remove-button x-on:click="removeMedia()" data-testid="upload-link-remove" />
                    </div>
                @endif
                <p x-show="linkReading" x-cloak class="text-xs text-rg-muted" data-testid="upload-link-reading">{{ __('ui.upload.link_reading') }}</p>
                {{-- A cross in the field whenever it holds a link: also when the link could not be read and
                     there is no preview to remove, the choice of a file or a link is one press away. --}}
                <div class="relative">
                    <x-ui.input
                        name="importedImageUrl"
                        type="url"
                        :raised="true"
                        class="pe-11"
                        wire:model.defer="importedImageUrl"
                        :placeholder="__('ui.upload.image_url_placeholder')"
                        :aria-label="__('ui.upload.or_paste_link')"
                        data-testid="upload-image-url-input"
                        x-on:input="$event.target.value.trim() !== '' ? useLink() : (imageTab = 'file'); linkAsk++; linkReading = $event.target.value.trim() !== ''"
                        x-on:input.debounce.800ms="readLink($event.target.value)"
                    />
                    <button
                        type="button"
                        x-show="imageTab === 'url'"
                        x-cloak
                        x-on:click="removeMedia()"
                        aria-label="{{ __('ui.upload.remove_media') }}"
                        title="{{ __('ui.upload.remove_media') }}"
                        data-testid="upload-link-clear"
                        class="absolute inset-e-2 top-1/2 grid size-7 -translate-y-1/2 place-items-center rounded-rgPill text-rg-muted transition hover:bg-rg-cardHover hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                    >
                        <x-ui.icon name="x" class="size-4" />
                    </button>
                </div>
                <p class="text-xs text-rg-muted" data-testid="upload-link-hint">{{ __('ui.upload.media_url_hint') }}</p>
                <div data-testid="field-error-image-url" x-show="!linkReading">
                    <x-input-error :messages="$errors->get('importedImageUrl')" />
                </div>
            </div>
            @endif
            </div>

        </div>

        {{-- Author's optional ground-truth answers to the voting questions. The toggle
             is Alpine-driven (entangled, no server round trip): with a wire:model.live
             checkbox the morph re-rendered the section and repainted the box unchecked,
             so the click never appeared to register. --}}
        @if($ratingGroups->isNotEmpty())
            {{-- No space-y here: it would put a margin under the checkbox row even while
                 the answers block is display:none (v4 space-y margins skip only the last
                 child, and the hidden block still counts as one), making the section's
                 bottom padding look bigger than the top. The answers block carries its
                 own mt-3 instead. --}}
            <div
                class="rounded-rgCard border border-rg-border bg-rg-card2 p-3"
                data-testid="upload-author-section"
                x-data="{ knowsAnswer: $wire.entangle('knowsCorrectAnswer') }"
            >
                <div class="flex items-start gap-3">
                    <x-ui.checkbox
                        id="knows_correct_answer"
                        x-model="knowsAnswer"
                        data-testid="upload-knows-answer-toggle"
                        class="mt-0.5"
                    />
                    <div>
                        <label for="knows_correct_answer" class="cursor-pointer text-sm font-medium text-rg-text">
                            {{ __('ui.upload.knows_answer') }}
                        </label>
                        <p class="mt-0.5 text-xs text-rg-muted">{{ __('ui.upload.knows_answer_hint') }}</p>
                    </div>
                </div>

                <div class="mt-3 space-y-3" data-testid="upload-author-answers" x-show="knowsAnswer" x-cloak>
                    @foreach($ratingGroups as $group)
                        <div>
                            <x-input-label for="author_answer_{{ $group->id }}" :value="$group->translatedLabel()" />
                            <select
                                id="author_answer_{{ $group->id }}"
                                wire:model.defer="authorAnswers.{{ $group->id }}"
                                data-testid="upload-author-answer-{{ $group->key }}"
                                class="mt-1 block w-full rounded-rgControl border border-rg-border2 bg-rg-card px-3 py-2 text-sm text-rg-text shadow-sm focus:border-rg-accent focus:outline-none focus:ring-1 focus:ring-rg-accent"
                            >
                                <option value="">{{ __('ui.upload.answer_not_selected') }}</option>
                                @foreach(app(\App\Support\Rating\ViewerRatingScales::class)->buttonsOf($group, auth()->user()) as $option)
                                    <option value="{{ $option->id }}">{{ $option->translatedLabel() }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endforeach
                    <div data-testid="field-error-author-answers" class="mt-1">
                        <x-input-error :messages="collect($errors->get('authorAnswers.*'))->flatten()->all()" />
                    </div>
                </div>
            </div>
        @endif

        {{-- Source URL — hidden when image loaded from URL (already captured above) --}}
        @if($uploadSettings->featureFlag('allow_url_imports'))
        {{-- Out of the link tab's way, unless the server found it wrong: then it is shown with what is
             wrong. Keyed by that, so the answer draws it afresh — a redraw keeps an x-show as it was. --}}
        <div
            wire:key="upload-source-{{ $errors->has('sourceUrl') ? 'invalid' : 'valid' }}"
            x-show="imageTab !== 'url' || @js($errors->has('sourceUrl'))"
        >
        @endif
            <x-input-label for="source_url" :value="__('ui.upload.source_url')" />
            <x-ui.input
                id="source_url"
                name="source_url"
                type="url"
                wire:model.defer="sourceUrl"
                :placeholder="__('ui.upload.source_url_placeholder')"
                class="mt-1"
            />
            <div data-testid="field-error-source-url" class="mt-1">
                <x-input-error :messages="$errors->get('sourceUrl')" />
            </div>
        @if($uploadSettings->featureFlag('allow_url_imports'))
        </div>
        @endif

        {{-- Tags — combobox with removable pills --}}
        <div>
            <x-input-label :value="__('ui.upload.tags')" />

            <div
                class="relative mt-1"
                data-testid="upload-tags"
                x-ref="tagBox"
            >
                {{-- Trigger / selected pills + search input --}}
                <div
                    class="flex min-h-[40px] cursor-text flex-wrap items-center gap-1.5 rounded-rgControl border border-rg-border2 bg-rg-card px-2.5 py-1.5 transition focus-within:border-rg-accent focus-within:ring-2 focus-within:ring-rg-accent/25"
                    x-on:click="tagOpen = true"
                    data-testid="upload-tag-field"
                >
                    {{-- Selected pills --}}
                    @foreach($selectedTags as $tag)
                        <span
                            class="inline-flex items-center gap-1 rounded-rgPill border border-rg-accentBorder bg-rg-accentSoft px-2 py-0.5 text-xs font-semibold text-rg-accent2"
                            data-testid="upload-selected-tag-{{ $tag['id'] }}"
                        >
                            <bdi>{{ $tag['name'] }}</bdi>
                            <button
                                type="button"
                                wire:click.stop="toggleTag({{ $tag['id'] }})"
                                class="cursor-pointer text-rg-accent2 hover:text-rg-accent focus-visible:outline-none"
                                aria-label="{{ __('ui.a11y.remove_tag', ['name' => $tag['name']]) }}"
                            >
                                <x-ui.icon name="x" class="size-3" />
                            </button>
                        </span>
                    @endforeach

                    {{-- Search input --}}
                    <input
                        type="text"
                        dir="auto"
                        x-ref="tagInput"
                        wire:model.live.debounce.200ms="tagSearch"
                        x-on:focus="tagOpen = true"
                        :placeholder="@js(count($tagIds) === 0 ? __('ui.upload.tags_search') : '')"
                        class="h-7 min-w-[80px] flex-1 appearance-none border-0 bg-transparent p-0 text-[13px] text-rg-text placeholder-rg-muted outline-none focus:border-0 focus:outline-none focus:ring-0"
                        data-testid="upload-tag-search"
                        autocomplete="off"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-controls="upload-tag-listbox"
                        :aria-expanded="tagOpen ? 'true' : 'false'"
                    />
                </div>

                {{-- Dropdown --}}
                <div
                    x-cloak
                    x-show="tagOpen"
                    class="absolute inset-x-0 z-30 mt-1 max-h-52 overflow-y-auto rounded-rgControl border border-rg-border bg-rg-card2 p-1 shadow-rgDropdown"
                    data-testid="upload-tag-menu"
                    role="listbox"
                    id="upload-tag-listbox"
                >
                    @forelse($unselectedTags as $tag)
                        <button
                            type="button"
                            wire:click="toggleTag({{ $tag['id'] }})"
                            class="flex w-full cursor-pointer items-center rounded-rgSm px-3 py-1.5 text-start text-[13px] text-rg-text2 transition hover:bg-rg-card hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                            data-testid="upload-tag-{{ $tag['id'] }}"
                            role="option"
                            id="upload-tag-option-{{ $tag['id'] }}"
                            aria-selected="false"
                        >
                            <bdi>{{ $tag['name'] }}</bdi>
                        </button>
                    @empty
                        <span class="block px-3 py-2 text-sm text-rg-muted">
                            {{ count($tagIds) > 0 ? __('ui.upload.tags_no_match') : __('ui.upload.tags_no_match') }}
                        </span>
                    @endforelse
                </div>
            </div>

            <div data-testid="field-error-tags" class="mt-1">
                <x-input-error :messages="$errors->get('tagIds')" />
                <x-input-error :messages="collect($errors->get('tagIds.*'))->flatten()->all()" />
            </div>
        </div>

        {{-- Category — public, feeds the sidebar "Categories" filter --}}
        @if($categories->isNotEmpty())
            <div>
                <x-input-label for="category_id" :value="__('ui.upload.category')" />
                <select
                    id="category_id"
                    wire:model.defer="categoryId"
                    data-testid="upload-category-select"
                    class="mt-1 block w-full rounded-rgControl border border-rg-border2 bg-rg-card px-3 py-2 text-sm text-rg-text shadow-sm focus:border-rg-accent focus:outline-none focus:ring-1 focus:ring-rg-accent"
                >
                    <option value="">{{ __('ui.upload.category_placeholder') }}</option>
                    @foreach($categories as $category)
                        <option value="{{ $category->id }}">{{ $category->translatedName() }}</option>
                    @endforeach
                </select>
                <div data-testid="field-error-category" class="mt-1">
                    <x-input-error :messages="$errors->get('categoryId')" />
                </div>
            </div>
        @endif

        @if($submitError)
            <x-ui.error-message
                :title="__('ui.upload.error_generic')"
                :message="$submitError"
            />
        @endif

        <div class="flex justify-end">
            {{-- Not while the file is still uploading or the link still being read: posting then would
                 find no picture yet. Closing the form stays open to the author. --}}
            <x-ui.button type="submit" wire:loading.attr="disabled" x-bind:disabled="formBusy" data-testid="upload-submit">
                <span wire:loading.remove wire:target="submit">{{ __('ui.upload.submit') }}</span>
                <span wire:loading wire:target="submit">{{ __('ui.upload.submitting') }}</span>
            </x-ui.button>
        </div>
    </form>
    @endif
</div>
