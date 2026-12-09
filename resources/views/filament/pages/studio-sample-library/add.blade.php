@php
    /*
     * Add samples (OVL-02): a drop zone that takes several files at once —
     * picked, or dropped on it — the files chosen, each with Remove, and
     * under “or paste text” a field for text copied from anywhere. Read
     * queues one import for each file and one for the text; a file not taken
     * is said by the drop zone with why, and stays out of the list; Read
     * waits while any file is on its way. Cancel, Escape and the scrim close
     * it: uploads still on their way are cancelled, and files chosen and not
     * read are dropped.
     */
@endphp

<x-admin.ui.drawer
    id="rg-admin-studio-samples-add"
    wide
    title="Add samples"
    subtitle="The model finds the titles, descriptions, comments and replies in them"
    x-on:dismiss="$wire.cancelUpload('incoming'); $wire.closeAdding()"
>
    <x-slot:leading>
        <x-admin.ui.icon name="upload" :size="18" />
    </x-slot:leading>

    <div class="rg-admin-editor-drawer">
        @unless ($configured)
            <div class="rg-admin-editor-drawer__notice">
                <x-admin.ui.inline-notice tone="warning">Reading samples is not configured, so no file can be read now.</x-admin.ui.inline-notice>
            </div>
        @endunless

        <section class="rg-admin-editor-drawer__section" aria-labelledby="rg-admin-studio-samples-files">
            <div class="rg-admin-section-label"><h3 id="rg-admin-studio-samples-files" class="rg-admin-section-label__text">Files</h3></div>

            <div
                class="rg-admin-studio__dropzone"
                x-data="{
                    dragging: false,
                    uploading: false,
                    {{-- Read waits for every upload, picked or dropped: it is told by a window event, being in the footer. --}}
                    busy(uploading) {
                        this.uploading = uploading
                        this.$dispatch('studio-samples-uploading', { uploading })
                    },
                }"
                x-bind:class="{ 'rg-admin-studio__dropzone--dragging': dragging }"
                x-on:dragover.prevent="dragging = true"
                x-on:dragleave.prevent="dragging = false"
                x-on:drop.prevent="dragging = false; if ($event.dataTransfer?.files?.length) { busy(true); $wire.uploadMultiple('incoming', Array.from($event.dataTransfer.files), () => busy(false), () => busy(false)) }"
                x-on:livewire-upload-start="busy(true)"
                x-on:livewire-upload-finish="busy(false)"
                x-on:livewire-upload-error="busy(false)"
                x-on:livewire-upload-cancel="busy(false)"
                data-testid="studio-samples-dropzone"
            >
                <span class="rg-admin-studio__dropzone-icon" aria-hidden="true"><x-admin.ui.icon name="files" :size="22" /></span>
                <p class="rg-admin-studio__dropzone-title">Drop files here</p>
                <p class="rg-admin-studio__dropzone-hint">JSON, HTML, CSV, text or Markdown, or JPEG, PNG or WebP screenshots · up to {{ $maxFileSize }} each, {{ \App\Filament\Pages\StudioSampleLibrary::MOST_FILES }} at a time</p>
                <x-admin.ui.button icon="upload" x-bind:disabled="uploading" x-on:click="$refs.files.click()" aria-describedby="rg-admin-studio-samples-files-note">Choose files</x-admin.ui.button>
                <input
                    type="file"
                    id="rg-admin-studio-samples-input"
                    class="rg-admin-sr-only"
                    tabindex="-1"
                    aria-hidden="true"
                    multiple
                    accept="{{ $accept }}"
                    x-ref="files"
                    wire:model="incoming"
                />
                <p id="rg-admin-studio-samples-files-note" class="rg-admin-hint" x-show="! uploading">Any site’s export works as it is: the model reads it, whatever its shape.</p>
                <p class="rg-admin-hint" x-show="uploading" x-cloak>Uploading…</p>
            </div>

            @php
                // What Livewire refused before the page saw the files — the whole batch, past its own upload limit.
                $uploadErrors = collect($errors->getMessages())->filter(fn (array $messages, string $key): bool => $key === 'incoming' || str_starts_with($key, 'incoming.'))->flatten()->unique()->values()->all();
            @endphp
            @if ($refused !== [] || $errors->has('files') || $uploadErrors !== [])
                <x-admin.ui.inline-notice tone="warning" role="alert" data-testid="studio-samples-refused">
                    @error('files')
                        {{ $message }}
                    @enderror
                    @foreach ($uploadErrors as $uploadError)
                        <p>None of the files dropped or picked together were taken: {{ $uploadError }}</p>
                    @endforeach
                    @if ($refused !== [])
                        <ul class="rg-admin-samples__refusals">
                            @foreach ($refused as $refusal)
                                <li><strong>{{ $refusal['name'] }}</strong> — {{ $refusal['message'] }}</li>
                            @endforeach
                        </ul>
                    @endif
                </x-admin.ui.inline-notice>
            @endif

            @if ($chosen !== [])
                <ul class="rg-admin-samples__chosen" aria-label="Files to read">
                    @foreach ($chosen as $key => $file)
                        <li class="rg-admin-samples__chosen-file" wire:key="studio-samples-chosen-{{ $key }}-{{ $file['name'] }}">
                            <x-admin.ui.icon name="file" :size="16" />
                            <span class="rg-admin-samples__chosen-name" title="{{ $file['name'] }}">{{ $file['name'] }}</span>
                            <span class="rg-admin-samples__chosen-size">{{ $file['size'] }}</span>
                            <x-admin.ui.icon-button icon="x" :label="'Remove '.$file['name']" variant="ghost" size="sm" wire:click="removeFile({{ $key }})" />
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="rg-admin-editor-drawer__section" aria-labelledby="rg-admin-studio-samples-paste">
            <div class="rg-admin-section-label"><h3 id="rg-admin-studio-samples-paste" class="rg-admin-section-label__text">Or paste text</h3></div>
            <x-admin.ui.textarea
                label="Text"
                id="rg-admin-studio-samples-pasted"
                :value="$pasted"
                :rows="8"
                :required="false"
                placeholder="Comments, titles or a whole thread, copied from anywhere"
                hint="Read as one more import, beside the files."
                :error="$errors->first('pasted') ?: null"
                wire:model="pasted"
            />
        </section>
    </div>

    <x-slot:footer>
        <p class="rg-admin-editor-drawer__note">Each file is one import, read by the model a part at a time: a paid request for every part — about {{ $budgets['json'] }} of JSON, or {{ $budgets['text'] }} of text.</p>
        <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
        <x-admin.ui.button
            variant="primary"
            icon="sparkles"
            wire:click="read"
            wire:loading.attr="disabled"
            wire:target="read,incoming"
            :disabled="! $configured"
            x-data="{ uploading: false }"
            x-on:studio-samples-uploading.window="uploading = $event.detail.uploading"
            x-bind:disabled="uploading || {{ $configured ? 'false' : 'true' }}"
        >Read</x-admin.ui.button>
    </x-slot:footer>
</x-admin.ui.drawer>
