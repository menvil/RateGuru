{{--
    Generate post and the title and description options on the Post step
    (StudioPlanTextSuggestionsCard), drawn in the places the Post text card
    keeps for them (studio-plan.post): Generate post in its header, how far
    the post and its thread have got under it, the titles over Final title
    and the descriptions over Final description. The final fields are the
    page's own and stay where they are; this card only draws beside them, so
    a new media draws it afresh without touching what is typed.

    Generate post: how far the post's request — the analysis, the titles and
    the descriptions, one paid request with the media — and its thread have
    got, and the button that writes both, the thread once the request has
    written the options, asking first when the thread would replace comments.
    Then the newest batch written for the media and the analysis the plan has
    now, in the post's language: its titles, with Write again — the options
    alone, a paid request — and its descriptions, No description first: what a
    post has until one is chosen. A batch written in another language is
    never shown: while the post is written again in the language just chosen,
    both lists wait for it (“Writing in Russian…”), and with nothing on its
    way they say what language the options were written in, with Write again.
    A new batch takes the place of the one before; while the request is on
    its way the batch before stays shown under a veil — “Writing a new post…”,
    “Writing new options…” or “Writing in Russian…” — its options out of reach
    (`aria-busy`, disabled) and the page's final fields dimmed and read-only
    (the `rgStudioPost` store's `writing`), since what lands may replace them;
    after it failed they are usable again and the failure is said above them
    — with no batch yet, both lists wait for the first, and a failure is said
    in their place. Choosing a title or a description puts it
    in the draft's final field, unsaved, marked here as in use; nothing is
    saved by itself. Read again every few seconds while the request or the
    thread is on its way — on whichever step the editor is — and once a
    language just chosen has stayed chosen long enough to be written in, and
    not at all otherwise. Every text is drawn escaped.

    The language is saved the moment it is chosen, by the plan's editor; one
    whose save was refused is saved first (`save-studio-plan`), so the post is
    written in the language it is saved with. Whether the post or its thread
    is on its way here is shared with the page (the `rgStudioPost` store), so
    its Write the thread again waits for it.
--}}
@php
    $poll = \App\Livewire\Admin\StudioPlanTextSuggestionsCard::POLL_SECONDS;
    $busy = $phase === 'queued' || $phase === 'running';
    $failed = $phase === 'failed' || $phase === 'stale';
    $lists = match (true) {
        $state !== 'ready' => 'empty',
        $batch !== null => 'ready',
        $busy || $rewritingIn !== null => 'loading',
        $failed && $elsewhere === null => 'failed',
        $elsewhere !== null => 'elsewhere',
        default => 'empty',
    };
    $meta = match (true) {
        $lists === 'loading' && $rewritingIn !== null => "Writing in {$rewritingIn}…",
        $lists === 'loading' => $phase === 'queued' ? 'Waiting for the post’s texts…' : 'Writing the post’s texts…',
        $lists === 'failed' => 'Generation failed',
        $lists === 'elsewhere' => "Written in {$elsewhere}",
        $lists === 'ready' => "Set {$batch['set']}".($batch['languageName'] !== null ? ' · '.$batch['languageName'] : '').($busy ? ' · new options on their way' : ''),
        default => 'Nothing generated yet',
    };
    $mediaReady = $media === 'ready';
    $threadBusy = $thread['phase'] === 'writing';
    // A request on its way that this card does not wait for yet — Write again, another tab's — is joined, never paid twice.
    $postBlocked = ! $mediaReady || $chaining || $threadBusy;
    // Generate post, in the Post text card's header: for a draft whose media can be written from, both requests configured.
    $offerPost = $state === 'ready' && $postConfigured && $draft && $configured;
    // The post's language as the draft holds it, typed and not saved yet included.
    $draftLanguage = '($wire.$parent?.postLanguage || '.\Illuminate\Support\Js::from($planLanguage).')';
    $unsavedLanguage = $draftLanguage.' !== '.\Illuminate\Support\Js::from($planLanguage);
    $places = ['titles' => '#rg-admin-studio-title-options', 'descriptions' => '#rg-admin-studio-description-options'];
    // Options already there while another post is written: veiled and out of reach until it lands or fails.
    $veiled = $writing && $lists === 'ready';
    $veil = match (true) {
        $rewritingIn !== null => "Writing in {$rewritingIn}…",
        $chaining => 'Writing a new post…',
        default => 'Writing new options…',
    };
@endphp

<div
    class="rg-admin-studio__texts"
    data-suggestions="{{ $phase ?? $state }}"
    data-thread="{{ $thread['phase'] }}"
    {{-- Also while the step is hidden: the thread is asked for once the post is written, wherever the editor is. --}}
    @if ($polling) wire:poll.{{ $poll }}s="check" @endif
    {{-- The post or its thread on its way, or about to be written again in a language just chosen: the page's Write the thread again waits for it. --}}
    x-data
    x-effect="if ($store.rgStudioPost) { $store.rgStudioPost.busy = {{ $chaining || $writing || $threadBusy ? 'true' : 'false' }}; $store.rgStudioPost.writing = {{ $writing ? 'true' : 'false' }} }"
>
    @if ($settlesInMs !== null)
        {{-- Asked once the language just chosen has stayed long enough to be written in; a later choice draws another in its place. --}}
        <span hidden wire:key="studio-language-settles-{{ $settlesAt }}" x-data x-init="setTimeout(() => $wire.check(), {{ $settlesInMs + 100 }})" data-testid="studio-language-settles"></span>
    @endif

    {{-- Generate post, in the header of the Post text card. --}}
    @teleport('#rg-admin-studio-post-generate')
        <div class="rg-admin-studio__post-generate">
            @if ($offerPost)
                <x-admin.ui.button
                    variant="primary"
                    icon="sparkles"
                    :disabled="$postBlocked"
                    x-bind:disabled="{{ $postBlocked ? 'true' : 'false' }}"
                    {{-- A language chosen and not saved yet: the plan's editor saves it first, then says to go on (POST_EVENT). --}}
                    x-on:click="{{ $unsavedLanguage }} ? $dispatch('save-studio-plan', { then: 'post' }) : $wire.generatePost()"
                    wire:loading.attr="disabled"
                    wire:target="generatePost"
                    aria-describedby="rg-admin-studio-post-note"
                    data-testid="studio-generate-post"
                >{{ $batch !== null || $thread['comments'] > 0 ? 'Generate post again' : 'Generate post' }}</x-admin.ui.button>
            @endif
        </div>
    @endteleport

    {{-- How far the post and its thread have got, under the header. --}}
    @teleport('#rg-admin-studio-post-progress')
        <div class="rg-admin-card__body rg-admin-studio__context-body" data-testid="studio-post-progress">
            @if ($state === 'gone')
                <p class="rg-admin-studio__empty">This draft was deleted.</p>
            @elseif ($state === 'no_image')
                <x-admin.ui.inline-notice tone="info">Add a photo or video above first: the post is written from it.</x-admin.ui.inline-notice>
            @elseif ($state === 'changed')
                <x-admin.ui.inline-notice tone="warning">
                    The media was changed after this draft was opened. Reload the draft to write the post for the media it has now.
                    <x-slot:actions>
                        <x-admin.ui.button size="sm" icon="refresh-cw" x-on:click="$dispatch('reload-studio-plan')">Reload</x-admin.ui.button>
                    </x-slot:actions>
                </x-admin.ui.inline-notice>
            @elseif (! $postConfigured)
                <x-admin.ui.inline-notice tone="info">Post generation is not configured. The post can still be written by hand.</x-admin.ui.inline-notice>
            @else
                <div class="rg-admin-studio__context-parts">
                    <div class="rg-admin-studio__context-part" data-post-part="post">
                        <span class="rg-admin-overline">The post</span>
                        @if ($media === 'processing')
                            <x-admin.ui.inline-notice tone="info" icon="clock" role="status">The video is being processed. The post can be written once it is ready.</x-admin.ui.inline-notice>
                        @elseif ($media === 'awaiting')
                            <x-admin.ui.inline-notice tone="info" icon="clock" role="status">The video is ready. Its post is written from it in a moment.</x-admin.ui.inline-notice>
                        @elseif ($media === 'failed')
                            <x-admin.ui.inline-notice tone="warning" role="status">The video couldn’t be processed, so there is nothing to write from. Replace it with another file or link.</x-admin.ui.inline-notice>
                        @elseif ($writing && $rewritingIn !== null)
                            <x-admin.ui.inline-notice tone="info" icon="clock" role="status" data-testid="studio-post-rewriting">Writing the post again in {{ $rewritingIn }}, its language now: the analysis, the titles and the descriptions, then its thread.</x-admin.ui.inline-notice>
                        @elseif ($writing)
                            <x-admin.ui.inline-notice tone="info" icon="clock" role="status">Writing the post from its media: the analysis, the titles and the descriptions.</x-admin.ui.inline-notice>
                        @elseif ($failed && $batch !== null)
                            {{-- The batch before is usable again under it. --}}
                            <x-admin.ui.inline-notice tone="warning" role="status">New options weren’t written: {{ $phase === 'stale' ? 'the texts did not arrive.' : $error }} The options below are still the media’s.</x-admin.ui.inline-notice>
                        @elseif ($phase === 'stale')
                            <x-admin.ui.inline-notice tone="warning" role="status">The post’s request did not finish. Try again.</x-admin.ui.inline-notice>
                        @elseif ($phase === 'failed')
                            <x-admin.ui.inline-notice tone="warning" role="status">The post wasn’t written: {{ $error }}</x-admin.ui.inline-notice>
                        @elseif ($batch !== null)
                            <p class="rg-admin-studio__context-analysis">{{ count($batch['titles']) }} {{ count($batch['titles']) === 1 ? 'title' : 'titles' }} and {{ count($batch['descriptions']) }} {{ count($batch['descriptions']) === 1 ? 'description' : 'descriptions' }}{{ $batch['languageName'] !== null ? ' in '.$batch['languageName'] : '' }}, with the analysis above.</p>
                        @else
                            <p class="rg-admin-hint">Not written yet.</p>
                        @endif
                    </div>

                    <div class="rg-admin-studio__context-part" data-post-part="thread">
                        <span class="rg-admin-overline">The thread</span>
                        @if ($threadBusy)
                            <x-admin.ui.inline-notice tone="info" icon="clock" role="status">Writing the thread for the post as it is saved. It replaces the discussion once it is ready — unless the post, its photo’s analysis or a persona changes first, which leaves it out of date.</x-admin.ui.inline-notice>
                        @elseif ($thread['phase'] === 'ready')
                            <x-admin.ui.inline-notice tone="info" icon="clock" role="status">The thread is written. It is taken in on the Discussion step.</x-admin.ui.inline-notice>
                        @elseif ($thread['phase'] === 'stale')
                            {{-- A paid thread the plan can no longer take in: said here, not only on the hidden Discussion step. --}}
                            <x-admin.ui.inline-notice tone="warning" role="status" data-testid="studio-thread-out-of-date">
                                The last thread was written for the post as it was before a change — a save, a new analysis or a persona — so it wasn’t taken in.
                                @if ($draft)
                                    <x-slot:actions>
                                        {{-- Waits while the post is on its way: the thread is written from what it writes. --}}
                                        <x-admin.ui.button size="sm" icon="refresh-cw" :disabled="$chaining || $writing" x-on:click="$wire.$parent.writeThreadAgain()">Write the thread again</x-admin.ui.button>
                                    </x-slot:actions>
                                @endif
                            </x-admin.ui.inline-notice>
                        @elseif ($thread['phase'] === 'kept')
                            {{-- Written to replace a discussion nobody had changed, which somebody changed meanwhile: the discussion stays. --}}
                            <x-admin.ui.inline-notice tone="info" role="status" data-testid="studio-thread-kept">
                                A thread was written in {{ $languageName }}, but the discussion was changed by hand, voted on or kept as is meanwhile, so it was kept.{{ $threadLanguageName !== null ? ' Write the thread in '.$languageName.', under the final texts, replaces it once you confirm.' : '' }}
                            </x-admin.ui.inline-notice>
                        @elseif ($thread['phase'] === 'failed')
                            <x-admin.ui.inline-notice tone="warning" role="status">The thread wasn’t written: {{ $thread['error'] }}</x-admin.ui.inline-notice>
                        @elseif ($threadLanguageName !== null)
                            {{-- Taken in, in a language the post no longer has: never shown as the post's current thread. --}}
                            <x-admin.ui.inline-notice tone="info" role="status" data-testid="studio-thread-other-language">
                                The thread’s {{ $thread['comments'] }} {{ $thread['comments'] === 1 ? 'comment is' : 'comments are' }} in {{ $threadLanguageName }}, and the post is in {{ $languageName }} now.
                                @if ($thread['untouched'] && $chaining)
                                    Unchanged since it was written, it is replaced by the thread written in {{ $languageName }} once the post is.
                                @elseif ($thread['untouched'])
                                    Write the thread in {{ $languageName }}, under the final texts, replaces it.
                                @else
                                    It was changed since it was written, so it isn’t replaced by itself: Write the thread in {{ $languageName }}, under the final texts, replaces it once you confirm.
                                @endif
                            </x-admin.ui.inline-notice>
                        @elseif ($thread['comments'] > 0)
                            <p class="rg-admin-studio__context-analysis">{{ $thread['comments'] }} {{ $thread['comments'] === 1 ? 'comment' : 'comments' }} on the Discussion step.</p>
                        @else
                            <p class="rg-admin-hint">Written once the post is, for its first title unless you type or choose another, as the Discussion step’s settings ask.</p>
                        @endif
                    </div>
                </div>

                @if ($draft && ! $configured)
                    <x-admin.ui.inline-notice tone="info" data-testid="studio-thread-not-configured">Thread generation is not configured, so Generate post is off. Write again writes the titles and descriptions alone.</x-admin.ui.inline-notice>
                @elseif ($draft)
                    <p id="rg-admin-studio-post-note" class="rg-admin-hint">Paid requests to OpenAI: one for the post from its media in {{ $languageName }}, the post’s language — the analysis, up to {{ $titleCount }} titles and a few descriptions — then one for its thread, and one more when the checks turn some of its comments down. A title you typed or chose stays; one Generate post put in gives way to the new first option. The thread is written for the title, description, author and date as saved, so those are saved before it is asked for — nothing else.</p>
                @endif
            @endif
        </div>
    @endteleport

    {{-- The titles over Final title, and the descriptions over Final description. --}}
    @foreach (['titles' => ['titles', 'useTitle', 'Use this title', 'postTitle', '38px'], 'descriptions' => ['descriptions', 'useDescription', 'Use this description', 'postDescription', '58px']] as $kind => [$noun, $method, $action, $draftField, $placeholderHeight])
        @teleport($places[$kind])
            <section
                @class(['rg-admin-studio__suggestion-group', 'rg-admin-studio__suggestion-group--writing' => $veiled])
                aria-labelledby="rg-admin-studio-suggestions-{{ $kind }}"
                aria-busy="{{ $writing ? 'true' : 'false' }}"
                data-suggestion-list="{{ $kind }}"
            >
                @php($rewritable = $kind === 'titles' && in_array($lists, ['ready', 'elsewhere'], true) && $draft && $postConfigured)
                <div class="rg-admin-studio__suggestion-head">
                    <div class="rg-admin-studio__suggestion-heading">
                        <h3 id="rg-admin-studio-suggestions-{{ $kind }}" class="rg-admin-studio__suggestion-title">{{ $lists === 'ready' ? count($batch[$kind]).' ' : '' }}{{ ucfirst($noun) }}</h3>
                        <p class="rg-admin-studio__suggestion-meta">{{ $meta }}</p>
                    </div>
                    @if ($rewritable)
                        {{-- The options alone, the analysis with them: no thread. --}}
                        <x-admin.ui.button
                            size="sm"
                            icon="refresh-cw"
                            :disabled="$writing || $threadBusy"
                            x-on:click="{{ $unsavedLanguage }} ? $dispatch('save-studio-plan', { then: 'suggest' }) : $wire.generate()"
                            wire:loading.attr="disabled"
                            wire:target="generate"
                            title="Writes the titles and descriptions again, with the analysis — a paid request. The thread stays as it is."
                        >{{ $lists === 'elsewhere' ? 'Write in '.$languageName : 'Write again' }}</x-admin.ui.button>
                    @endif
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
                        @if ($draft && $postConfigured)
                            {{-- As Write again: a language chosen and not saved yet is saved first, so the retry is written in it. --}}
                            <x-admin.ui.button size="sm" x-on:click="{{ $unsavedLanguage }} ? $dispatch('save-studio-plan', { then: 'suggest' }) : $wire.generate()" wire:loading.attr="disabled" wire:target="generate">Try again</x-admin.ui.button>
                        @endif
                    </div>
                @elseif ($lists === 'ready' && ($batch[$kind] !== [] || $kind === 'descriptions'))
                    <div class="rg-admin-studio__suggestion-options">
                    @if ($veiled)
                        {{-- Over the options while another post is written: they may be replaced, so none is chosen meanwhile. The status line says it too. --}}
                        <div class="rg-admin-studio__suggestion-veil" aria-hidden="true" data-testid="studio-options-veil">
                            <span class="rg-admin-studio__suggestion-veil-label"><x-admin.ui.icon name="loader" :size="14" class="rg-admin-studio__spinner" />{{ $veil }}</span>
                        </div>
                    @endif
                    <ol class="rg-admin-studio__suggestion-list">
                        @if ($kind === 'descriptions')
                            {{-- No description: what a post has until one is chosen, and what most posts have. --}}
                            <li wire:key="suggestion-descriptions-{{ $batch['id'] }}-none">
                                @if ($draft)
                                    <button
                                        type="button"
                                        class="rg-admin-studio__suggestion rg-admin-studio__suggestion--choosable rg-admin-studio__suggestion--none"
                                        x-data
                                        x-bind:class="{ 'rg-admin-studio__suggestion--used': String($wire.$parent?.postDescription ?? '').trim() === '' }"
                                        wire:click="useNoDescription({{ $batch['id'] }})"
                                        @disabled($veiled)
                                        data-testid="studio-no-description"
                                    >
                                @else
                                    <div class="rg-admin-studio__suggestion rg-admin-studio__suggestion--none">
                                @endif
                                    <span class="rg-admin-studio__suggestion-number" aria-hidden="true">–</span>
                                    <span class="rg-admin-studio__suggestion-text">@if ($draft)<span class="rg-admin-sr-only">Use </span>@endif No description</span>
                                    <span class="rg-admin-studio__suggestion-used" x-data x-show="String($wire.$parent?.postDescription ?? '').trim() === ''" x-cloak>
                                        <x-admin.ui.icon name="circle-check" :size="16" /><span class="rg-admin-sr-only">In use</span>
                                    </span>
                                @if ($draft)
                                    </button>
                                @else
                                    </div>
                                @endif
                            </li>
                        @endif
                        @foreach ($batch[$kind] as $index => $text)
                            <li wire:key="suggestion-{{ $kind }}-{{ $batch['id'] }}-{{ $index }}">
                                @if ($draft)
                                    <button
                                        type="button"
                                        class="rg-admin-studio__suggestion rg-admin-studio__suggestion--choosable"
                                        x-data
                                        x-bind:class="{ 'rg-admin-studio__suggestion--used': $wire.$parent?.{{ $draftField }} === @js($text) }"
                                        wire:click="{{ $method }}({{ $batch['id'] }}, {{ $index }})"
                                        @disabled($veiled)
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
                    @if ($kind === 'descriptions' && $batch['descriptions'] === [])
                        <p class="rg-admin-studio__suggestion-empty">No descriptions this time: most posts have none.</p>
                    @endif
                    </div>
                @else
                    <p class="rg-admin-studio__suggestion-empty" @if ($lists === 'elsewhere') data-testid="studio-options-elsewhere" @endif>
                        @if ($lists === 'ready')
                            No {{ $noun }} this time.
                        @elseif ($lists === 'elsewhere')
                            {{-- Never shown as the post's: written in a language it no longer has. --}}
                            The {{ $noun }} were written in {{ $elsewhere }}, and the post is in {{ $languageName }} now.{{ $kind === 'titles' && $rewritable ? ' Write them in '.$languageName.' above.' : '' }}
                        @elseif ($state === 'ready' && $postConfigured && $draft)
                            Generate post: one request writes the analysis, the titles and the descriptions from the media.
                        @else
                            No {{ $noun }} yet.
                        @endif
                    </p>
                @endif
            </section>
        @endteleport
    @endforeach

    @if ($confirmingPost)
        <x-admin.ui.confirm-dialog title="Write the post again?" tone="warning" icon="sparkles" id="rg-admin-studio-post-replace" x-on:dismiss="$wire.closeConfirmation()">
            The post is written from its media again, then its thread, which replaces every comment: its text, persona and timing. A title you typed or chose, and the description, stay as they are; a title Generate post put in gives way to the new first option.
            <x-slot:details>
                <ul class="rg-admin-dialog-facts">
                    <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="message-square" :size="16" />{{ $thread['comments'] }} current {{ $thread['comments'] === 1 ? 'comment is' : 'comments are' }} replaced</li>
                    <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="sparkles" :size="16" />Two requests to OpenAI, or three when the thread is asked again for comments the checks turned down — each a paid request</li>
                </ul>
            </x-slot:details>
            <x-slot:actions>
                <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
                <x-admin.ui.button variant="primary" icon="sparkles" x-on:click="hide(); $wire.confirmPost()">Write the post again</x-admin.ui.button>
            </x-slot:actions>
        </x-admin.ui.confirm-dialog>
    @endif
</div>
