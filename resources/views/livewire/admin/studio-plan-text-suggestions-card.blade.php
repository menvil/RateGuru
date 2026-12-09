{{--
    Title and description options on the Post step (StudioPlanTextSuggestionsCard),
    as three cards side by side until they no longer fit. Context: the photo,
    what its analysis says, and Generate — Write again once there are options,
    Try again after a failure — one paid request that writes the photo's
    analysis and the options together. Then the newest batch written for the
    photo and the analysis the plan has now: its titles in one card, its
    descriptions in another. A new batch takes the place of the one before;
    while the request is on its way, or after it failed, the batch before
    stays usable and the failure is said above it — with no batch yet, both
    lists wait for the first, and a failure is said in their place. Choosing a title or a description puts it in the
    draft's final field, unsaved, marked here as in use; nothing is generated
    or saved by itself. Read again every few seconds while the request is on
    its way, and not at all otherwise. Every text is drawn escaped.
--}}
@php
    $poll = \App\Livewire\Admin\StudioPlanTextSuggestionsCard::POLL_SECONDS;
    $busy = $phase === 'queued' || $phase === 'running';
    $failed = $phase === 'failed' || $phase === 'stale';
    $label = match (true) {
        $failed => 'Try again',
        $batch !== null => 'Write again',
        default => 'Generate suggestions',
    };
    $lists = match (true) {
        $state !== 'ready' => 'empty',
        $batch !== null => 'ready',
        $busy => 'loading',
        $failed => 'failed',
        default => 'empty',
    };
    $meta = match ($lists) {
        'loading' => $phase === 'queued' ? 'Waiting for the post’s texts…' : 'Writing the post’s texts…',
        'failed' => 'Generation failed',
        'ready' => "Set {$batch['set']}".($busy ? ' · new options on their way' : ''),
        default => 'Nothing generated yet',
    };
@endphp

<div
    class="rg-admin-studio__texts"
    data-suggestions="{{ $phase ?? $state }}"
    @if ($polling) wire:poll.{{ $poll }}s.visible @endif
>
    <x-admin.ui.card flush title="Context" class="rg-admin-studio__context">
        <div class="rg-admin-card__body rg-admin-studio__context-body">
            <figure class="rg-admin-studio__context-photo">
                @if ($photo !== null)
                    <img src="{{ $photo }}" alt="The post’s photo" class="rg-admin-studio__context-image" />
                @else
                    <span class="rg-admin-studio__preview-empty"><x-admin.ui.icon name="image" :size="32" />No photo</span>
                @endif
            </figure>

            <div class="rg-admin-studio__context-part">
                <span class="rg-admin-overline">Photo analysis</span>
                @if ($summary !== null)
                    <p class="rg-admin-studio__context-analysis">{{ $summary }}</p>
                @elseif ($state === 'gone')
                    <p class="rg-admin-studio__empty">This draft was deleted.</p>
                @elseif ($state === 'no_image')
                    <x-admin.ui.inline-notice tone="info">Add a photo on the Image step first: the post’s texts are written from it.</x-admin.ui.inline-notice>
                @elseif ($state === 'changed')
                    <x-admin.ui.inline-notice tone="warning">
                        The photo was changed after this draft was opened. Reload the draft to write texts for the photo it has now.
                        <x-slot:actions>
                            <x-admin.ui.button size="sm" icon="refresh-cw" x-on:click="$dispatch('reload-studio-plan')">Reload</x-admin.ui.button>
                        </x-slot:actions>
                    </x-admin.ui.inline-notice>
                @elseif ($busy)
                    <x-admin.ui.inline-notice tone="info" icon="clock" role="status">The photo is being analysed and the post’s texts written with it.</x-admin.ui.inline-notice>
                @else
                    <p class="rg-admin-hint">Not written yet.</p>
                @endif
            </div>

            @if ($state === 'ready' && $failed && $batch !== null)
                <x-admin.ui.inline-notice tone="warning" role="status">
                    New options weren’t written: {{ $phase === 'stale' ? 'the texts did not arrive.' : $error }} The options below are still the photo’s.
                </x-admin.ui.inline-notice>
            @endif

            @if ($state === 'ready' && ! $configured)
                <x-admin.ui.inline-notice tone="info">Text suggestions are not configured.</x-admin.ui.inline-notice>
            @elseif ($state === 'ready' && $draft)
                <div class="rg-admin-studio__context-part">
                    <div>
                        <x-admin.ui.button
                            :variant="$batch === null && ! $failed ? 'primary' : 'secondary'"
                            icon="sparkles"
                            :disabled="$busy"
                            wire:click="generate"
                            wire:loading.attr="disabled"
                            wire:target="generate"
                            aria-describedby="rg-admin-studio-suggestions-note"
                        >{{ $label }}</x-admin.ui.button>
                    </div>
                    <p id="rg-admin-studio-suggestions-note" class="rg-admin-hint">One request to OpenAI with the photo writes its analysis and up to {{ $titleCount }} titles and a few descriptions — a paid call. The analysis on the Image step is written again with them.</p>
                </div>
            @endif
        </div>
    </x-admin.ui.card>

    @foreach (['titles' => ['titles', 'useTitle', 'Use this title', 'postTitle', '38px'], 'descriptions' => ['descriptions', 'useDescription', 'Use this description', 'postDescription', '58px']] as $kind => [$noun, $method, $action, $draftField, $placeholderHeight])
        <section class="rg-admin-card rg-admin-studio__suggestion-card" aria-labelledby="rg-admin-studio-suggestions-{{ $kind }}" data-suggestion-list="{{ $kind }}">
            <div class="rg-admin-card__header">
                <h2 id="rg-admin-studio-suggestions-{{ $kind }}" class="rg-admin-card__title">{{ $lists === 'ready' ? count($batch[$kind]).' ' : '' }}{{ ucfirst($noun) }}</h2>
                <p class="rg-admin-card__description">{{ $meta }}</p>
            </div>

            @if ($lists === 'loading')
                <div class="rg-admin-studio__suggestion-waiting" role="status" aria-label="{{ $meta }}">
                    @foreach ($kind === 'titles' ? range(1, $titleCount) : ($descriptionCount > 0 ? range(1, $descriptionCount) : []) as $placeholder)
                        <x-admin.ui.skeleton shape="box" tone="soft" :height="$placeholderHeight" />
                    @endforeach
                </div>
            @elseif ($lists === 'failed')
                <div class="rg-admin-studio__suggestion-failure" role="status">
                    <span class="rg-admin-studio__suggestion-failure-icon" aria-hidden="true"><x-admin.ui.icon name="circle-alert" :size="17" /></span>
                    <p class="rg-admin-studio__suggestion-failure-title">Generation failed</p>
                    <p class="rg-admin-studio__suggestion-failure-text">{{ $phase === 'stale' ? 'The texts did not arrive. Try again.' : $error }} The final title and description are unchanged.</p>
                    @if ($draft && $configured)
                        <x-admin.ui.button size="sm" wire:click="generate" wire:loading.attr="disabled" wire:target="generate">Try again</x-admin.ui.button>
                    @endif
                </div>
            @elseif ($lists === 'ready' && $batch[$kind] !== [])
                <ol class="rg-admin-studio__suggestion-list">
                    @foreach ($batch[$kind] as $index => $text)
                        <li wire:key="suggestion-{{ $kind }}-{{ $batch['id'] }}-{{ $index }}">
                            @if ($draft)
                                <button
                                    type="button"
                                    class="rg-admin-studio__suggestion rg-admin-studio__suggestion--choosable"
                                    x-data
                                    x-bind:class="{ 'rg-admin-studio__suggestion--used': $wire.$parent?.{{ $draftField }} === @js($text) }"
                                    wire:click="{{ $method }}({{ $batch['id'] }}, {{ $index }})"
                                >
                            @else
                                <div class="rg-admin-studio__suggestion">
                            @endif
                                <span class="rg-admin-studio__suggestion-number" aria-hidden="true">{{ $index + 1 }}</span>
                                <span class="rg-admin-studio__suggestion-text">@if ($draft)<span class="rg-admin-sr-only">{{ $action }}: </span>@endif{{ $text }}</span>
                                <span class="rg-admin-studio__suggestion-used" x-data x-show="$wire.$parent?.{{ $draftField }} === @js($text)" x-cloak>
                                    <x-admin.ui.icon name="circle-check" :size="16" /><span class="rg-admin-sr-only">In use</span>
                                </span>
                            @if ($draft)
                                </button>
                            @else
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ol>
            @else
                <p class="rg-admin-studio__suggestion-empty">
                    @if ($lists === 'ready')
                        No {{ $noun }} this time: most posts have none.
                    @elseif ($state === 'ready' && $configured && $draft)
                        Generate: one request writes the photo’s analysis, titles and descriptions.
                    @else
                        No {{ $noun }} yet.
                    @endif
                </p>
            @endif
        </section>
    @endforeach
</div>
