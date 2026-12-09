{{--
    What the model sees (StudioPlanImageAnalysisCard): the analysis of the
    saved photo or video, folded under it in the media card — technical
    context for the text generators, not something the admin works from — to
    one line that says how far it has got: on its way, waiting or analysing,
    done with a count of what it found (and motion, for a video or GIF seen as
    frames), or why there is none. What needs the admin is said on that line
    whether it is open or not — a failure in its own words, a photo changed
    elsewhere, a video that couldn't be processed — with Try again or Reload
    right under it. The line is a native fold (`details`): opened by keyboard
    or pointer, also on a plan no longer a draft, whose step disables every
    button; open or folded as it was left through every redraw, and folded
    again for every new photo. Opened, it shows the rest: what the analysis
    says, field by field, when and with what it was written, Re-run analysis,
    and what the photo is. Re-run analysis and Try again are each a paid
    request of their own, never part of Save draft. The first analysis is
    asked for the moment a photo is stored. A re-run is shown as the first run
    was: what the analysis said before is gone from the card the moment it is
    asked for, and only the new result, or why there is none, takes its place.
    Read again every few seconds while an attempt is queued or running —
    whether the line is on screen or not — and not at all otherwise.

    While a new photo is on its way — uploaded, processed or imported, as the
    media announces with `rg-studio-photo-phase` — the line says so, and
    nothing of the photo before is shown.

    The post's request writes the analysis with the titles and descriptions:
    while Post text's card says one is written, or about to be in a language
    just chosen (the `rgStudioPost` store's `writing`), the card is drawn again,
    and an analysis still done waits as a re-run does — “Waiting for
    analysis…” over placeholders, nothing of the analysis before shown — so a
    post written again looks as the first did.
--}}
@php
    $poll = \App\Livewire\Admin\StudioPlanImageAnalysisCard::POLL_SECONDS;
    $arriving = [
        'uploading' => 'Uploading photo…',
        'processing' => 'Processing photo…',
        'importing' => 'Importing photo…',
    ];
    // The analysis of a saved photo, ready to be shown: neither the draft nor the media stands in its way.
    $current = $state === 'current' && $media === 'ready';
    // Done, and so what a post written again writes anew: it waits while Post text's card says one is written.
    $done = $current && $phase === 'completed';
    // The folded line: what it says, whether it needs the admin, and the action that does.
    [$said, $warning, $act] = match (true) {
        $state === 'gone' => ['This draft was deleted.', false, null],
        $state === 'no_image' => [$configured ? 'The analysis starts as soon as a photo is added.' : 'Photo analysis is not configured.', false, null],
        $state === 'changed' => ['The photo was changed after this draft was opened. Reload the draft to analyse the photo it has now.', true, 'reload'],
        // A video is analysed from its frames once processing has made its master (AnalyseReadyStudioMediaAction).
        $media === 'processing' => ["The {$clip} is being processed. It is analysed as soon as it is ready.", false, null],
        $media === 'awaiting' => ["The {$clip} is ready. Its analysis starts in a moment.", false, null],
        $media === 'failed' => ["The {$clip} couldn’t be processed, so there is nothing to analyse. Replace it with another file or link.", true, null],
        $phase === 'queued' => ['Waiting for analysis…', false, null],
        $phase === 'running' => ['Analysing photo…', false, null],
        $phase === 'stale' => ['The analysis did not finish. Try again.', true, $configured && $draft ? 'retry' : null],
        $phase === 'failed' => [(string) $error, true, $configured && $draft ? 'retry' : null],
        // Nothing found only for a stored result that is no description, of which nothing is shown either.
        $phase === 'completed' => [$found !== [] ? implode(' · ', $found) : 'Nothing noted', false, null],
        ! $configured => ['Photo analysis is not configured.', false, null],
        default => ['This photo has not been analysed yet.', false, null],
    };
@endphp

<div
    class="rg-admin-studio__analysis"
    data-analysis="{{ $phase ?? $state }}"
    {{-- writing: Post text's card says a post is written; waits: this analysis, done, is written again with it. --}}
    x-data="{ arriving: '', writing: false, done: false, get waits() { return this.done && this.writing } }"
    {{-- Drawn again as the post's request starts and ends, so the line follows it as it follows a re-run. --}}
    x-effect="done = {{ $done ? 'true' : 'false' }}; const now = Boolean($store.rgStudioPost?.writing); if (now !== writing) { writing = now; $wire.$refresh() }"
    x-on:rg-studio-photo-phase.window="arriving = $event.detail?.phase ?? ''"
    {{-- Also off screen, as Generate post is: the line is never behind the options written with the analysis. --}}
    @if ($polling) wire:poll.{{ $poll }}s @endif
>
    {{--
        Native, so it opens on a read-only plan too, where the step's fieldset
        disables every button; its own `open` is left alone by every redraw.
    --}}
    <details class="rg-admin-studio__analysis-fold" wire:ignore.self data-testid="studio-analysis-fold">
        <summary class="rg-admin-studio__analysis-line">
            <x-admin.ui.icon name="chevron-right" :size="16" class="rg-admin-studio__analysis-chevron" />
            <span class="rg-admin-studio__analysis-title">What the model sees</span>
            <span class="rg-admin-studio__analysis-badge" x-show="arriving === '' && ! waits">
                <x-admin.ui.badge :tone="$badge['tone']" :dot="$badge['dot']">{{ $badge['label'] }}</x-admin.ui.badge>
            </span>
            <span class="rg-admin-studio__analysis-badge" x-show="arriving === '' && waits" x-cloak>
                <x-admin.ui.badge tone="info" :dot="false">Analysing</x-admin.ui.badge>
            </span>
            {{-- Read out by the status under the fold instead, which says each change as it comes. --}}
            <span @class(['rg-admin-studio__analysis-state', 'rg-admin-studio__analysis-state--warning' => $warning]) aria-hidden="true" data-testid="studio-analysis-state">
                @foreach ($arriving as $arrivingPhase => $text)
                    <span x-show="arriving === '{{ $arrivingPhase }}'" x-cloak>{{ $text }}</span>
                @endforeach
                <span class="rg-admin-studio__analysis-said" x-show="arriving === '' && waits" x-cloak data-testid="studio-analysis-asked"><span>Waiting for analysis…</span></span>
                <span class="rg-admin-studio__analysis-said" x-show="arriving === '' && ! waits">@if ($warning)<x-admin.ui.icon name="circle-alert" :size="14" class="rg-admin-studio__analysis-state-icon" />@endif<span>{{ $said }}</span></span>
            </span>
        </summary>

        <div class="rg-admin-studio__analysis-details" id="rg-admin-studio-analysis-details">
            <p class="rg-admin-hint">Technical context for the text generators. Not shown to visitors.</p>

            @if ($current)
                <div class="rg-admin-studio__stack" x-show="arriving === ''">
                    @if ($phase === 'queued' || $phase === 'running')
                        <div class="rg-admin-studio__analysis-waiting" aria-hidden="true" wire:key="analysis-waiting">
                            <x-admin.ui.skeleton width="92%" />
                            <x-admin.ui.skeleton width="78%" />
                            <x-admin.ui.skeleton width="64%" />
                        </div>
                    @elseif ($done)
                        {{-- The same placeholders while a post written again writes this analysis anew. --}}
                        <div class="rg-admin-studio__analysis-waiting" aria-hidden="true" wire:key="analysis-waiting-asked" x-show="waits" x-cloak>
                            <x-admin.ui.skeleton width="92%" />
                            <x-admin.ui.skeleton width="78%" />
                            <x-admin.ui.skeleton width="64%" />
                        </div>
                    @endif

                    @if ($sections !== null && $phase === 'completed')
                        <dl class="rg-admin-studio__analysis-sections" aria-label="Photo analysis" x-show="! waits">
                            @foreach ($sections as $section)
                                <div class="rg-admin-studio__analysis-section">
                                    <dt class="rg-admin-studio__analysis-label">{{ $section['label'] }}</dt>
                                    <dd class="rg-admin-studio__analysis-value">
                                        @if (isset($section['items']))
                                            @if ($section['items'] === [])
                                                <span class="rg-admin-studio__empty">None noted</span>
                                            @else
                                                <ul class="rg-admin-studio__analysis-list">
                                                    @foreach ($section['items'] as $item)
                                                        <li>{{ $item }}</li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                        @elseif ($section['text'] === '')
                                            <span class="rg-admin-studio__empty">None noted</span>
                                        @else
                                            {{ $section['text'] }}
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                        <p class="rg-admin-hint" x-show="! waits">Analysed {{ $analysedAt }}{{ $model !== null ? ' with '.$model : '' }}.</p>
                    @endif

                    @if (! $configured && $phase !== null)
                        {{-- Said on the line itself when there is nothing else to say. --}}
                        <x-admin.ui.inline-notice tone="info">Photo analysis is not configured.</x-admin.ui.inline-notice>
                    @elseif ($configured && $draft && ($phase === null || $phase === 'completed'))
                        <div class="rg-admin-studio__analysis-actions" x-show="! waits">
                            <x-admin.ui.button size="sm" icon="refresh-cw" wire:click="analyze('{{ $attemptId }}')" wire:loading.attr="disabled" wire:target="analyze" aria-describedby="rg-admin-studio-analysis-note">Re-run analysis</x-admin.ui.button>
                            <p id="rg-admin-studio-analysis-note" class="rg-admin-hint">Re-running sends the photo to OpenAI again — a new, paid request.</p>
                        </div>
                    @endif
                </div>
            @endif

            @if ($photo !== [])
                <div class="rg-admin-studio__analysis-photo" x-show="arriving === ''">
                    <dl class="rg-admin-detail-list" aria-label="The photo">
                        @foreach ($photo as [$icon, $label, $value])
                            <div class="rg-admin-detail-row">
                                <x-admin.ui.icon :name="$icon" class="rg-admin-detail-row__icon" />
                                <dt class="rg-admin-detail-row__label">{{ $label }}</dt>
                                <dd class="rg-admin-detail-row__value rg-admin-studio__analysis-fact">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            @endif
        </div>
    </details>

    {{-- What needs the admin, with the action it needs: under the line, whether it is open or not. --}}
    @if ($act !== null)
        <div class="rg-admin-studio__analysis-attention" x-show="arriving === ''">
            @if ($act === 'retry')
                <x-admin.ui.button size="sm" icon="rotate-ccw" wire:click="analyze('{{ $attemptId }}')" wire:loading.attr="disabled" wire:target="analyze" aria-describedby="rg-admin-studio-analysis-note">Try again</x-admin.ui.button>
                <p id="rg-admin-studio-analysis-note" class="rg-admin-hint rg-admin-studio__analysis-note">The photo is sent to OpenAI again — a new, paid request.</p>
            @else
                <x-admin.ui.button size="sm" icon="refresh-cw" x-on:click="$dispatch('reload-studio-plan')">Reload</x-admin.ui.button>
            @endif
        </div>
    @endif

    {{-- The line as it is read out: each change said as it comes, the line itself being the fold's button. --}}
    <p class="rg-admin-sr-only" role="status">
        @foreach ($arriving as $arrivingPhase => $text)
            <span x-show="arriving === '{{ $arrivingPhase }}'" x-cloak>{{ $text }}</span>
        @endforeach
        <span x-show="arriving === '' && waits" x-cloak>Waiting for analysis…</span>
        <span x-show="arriving === '' && ! waits">{{ $said }}</span>
    </p>
</div>
