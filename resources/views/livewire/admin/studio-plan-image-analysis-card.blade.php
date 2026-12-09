{{--
    What the model sees (StudioPlanImageAnalysisCard): the analysis of the
    saved photo or video, folded under it in the media card — technical
    context for the text generators, not something the admin works from — to
    one line that says how far it has got: on its way, waiting or analysing,
    done with a count of what it found (and motion, for a video or GIF seen as
    frames), or why there is none. What needs the admin is said on that line
    whether it is open or not: a failure in its own words with Try again, a
    photo changed elsewhere with Reload, a video that couldn't be processed.
    Opened — a button that says whether it is, folded again for every new
    photo — it shows the rest: what the analysis says, field by field, when and
    with what it was written, Re-run analysis, and what the photo is. Re-run
    analysis and Try again are each a paid request of their own, never part of
    Save draft. The first analysis is asked for the moment a photo is stored. A
    re-run is shown as the first run was: what the analysis said before is gone
    from the card the moment it is asked for, and only the new result, or why
    there is none, takes its place. Read again every few seconds while an
    attempt is queued or running, and not at all otherwise.

    While a new photo is on its way — uploaded, processed or imported, as the
    media announces with `rg-studio-photo-phase` — the line says so, and
    nothing of the photo before is shown.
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
        $phase === 'completed' => [$found !== [] ? implode(' · ', $found) : 'Nothing noted', false, null],
        ! $configured => ['Photo analysis is not configured.', false, null],
        default => ['This photo has not been analysed yet.', false, null],
    };
@endphp

<div
    class="rg-admin-studio__analysis"
    data-analysis="{{ $phase ?? $state }}"
    x-data="{ arriving: '', expanded: false }"
    x-on:rg-studio-photo-phase.window="arriving = $event.detail?.phase ?? ''"
    @if ($polling) wire:poll.{{ $poll }}s.visible @endif
>
    <div class="rg-admin-studio__analysis-line">
        <h3 class="rg-admin-studio__analysis-heading">
            <button
                type="button"
                class="rg-admin-studio__analysis-toggle"
                aria-controls="rg-admin-studio-analysis-details"
                aria-expanded="false"
                x-bind:aria-expanded="expanded ? 'true' : 'false'"
                x-on:click="expanded = ! expanded"
                data-testid="studio-analysis-toggle"
            >
                <x-admin.ui.icon name="chevron-right" :size="16" class="rg-admin-studio__analysis-chevron" />
                <span>What the model sees</span>
            </button>
        </h3>
        <span class="rg-admin-studio__analysis-badge" x-show="arriving === ''">
            <x-admin.ui.badge :tone="$badge['tone']" :dot="$badge['dot']">{{ $badge['label'] }}</x-admin.ui.badge>
        </span>
        <p @class(['rg-admin-studio__analysis-state', 'rg-admin-studio__analysis-state--warning' => $warning]) role="status" data-testid="studio-analysis-state">
            @foreach ($arriving as $arrivingPhase => $text)
                <span x-show="arriving === '{{ $arrivingPhase }}'" x-cloak>{{ $text }}</span>
            @endforeach
            <span class="rg-admin-studio__analysis-said" x-show="arriving === ''">@if ($warning)<x-admin.ui.icon name="circle-alert" :size="14" class="rg-admin-studio__analysis-state-icon" />@endif<span>{{ $said }}</span></span>
        </p>
        @if ($act === 'retry')
            <span class="rg-admin-studio__analysis-act" x-show="arriving === ''">
                <x-admin.ui.button size="sm" icon="rotate-ccw" wire:click="analyze('{{ $attemptId }}')" wire:loading.attr="disabled" wire:target="analyze" aria-describedby="rg-admin-studio-analysis-note">Try again</x-admin.ui.button>
            </span>
        @elseif ($act === 'reload')
            <span class="rg-admin-studio__analysis-act" x-show="arriving === ''">
                <x-admin.ui.button size="sm" icon="refresh-cw" x-on:click="$dispatch('reload-studio-plan')">Reload</x-admin.ui.button>
            </span>
        @endif
    </div>
    @if ($act === 'retry')
        <p id="rg-admin-studio-analysis-note" class="rg-admin-hint rg-admin-studio__analysis-note" x-show="arriving === ''">The photo is sent to OpenAI again — a new, paid request.</p>
    @endif

    <div class="rg-admin-studio__analysis-details" id="rg-admin-studio-analysis-details" x-show="expanded" x-cloak>
        <p class="rg-admin-hint">Technical context for the text generators. Not shown to visitors.</p>

        @if ($current)
            <div class="rg-admin-studio__stack" x-show="arriving === ''">
                @if ($phase === 'queued' || $phase === 'running')
                    <div class="rg-admin-studio__analysis-waiting" aria-hidden="true">
                        <x-admin.ui.skeleton width="92%" />
                        <x-admin.ui.skeleton width="78%" />
                        <x-admin.ui.skeleton width="64%" />
                    </div>
                @endif

                @if ($sections !== null && $phase === 'completed')
                    <dl class="rg-admin-studio__analysis-sections" aria-label="Photo analysis">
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
                    <p class="rg-admin-hint">Analysed {{ $analysedAt }}{{ $model !== null ? ' with '.$model : '' }}.</p>
                @endif

                @if (! $configured && $phase !== null)
                    {{-- Said on the line itself when there is nothing else to say. --}}
                    <x-admin.ui.inline-notice tone="info">Photo analysis is not configured.</x-admin.ui.inline-notice>
                @elseif ($configured && $draft && ($phase === null || $phase === 'completed'))
                    <div class="rg-admin-studio__analysis-actions">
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
</div>
