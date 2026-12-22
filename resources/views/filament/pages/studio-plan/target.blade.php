{{--
    Comments for a published post (a boost): the post they are for, over
    every step — its picture, title, author, when it was published, whether
    a member or Content Studio published it, how many comments it shows, its
    up and down votes and how many answered each option of each rating
    question — the figures the post's page shows a visitor — and a link to
    it — how far the analysis of its media has got, with Run
    analysis again once it failed or stopped, and the language the comments
    are written in, saved with the draft. While the analysis runs the page
    is read again every few seconds, so its end — done or failed — shows by
    itself. A post deleted for good, or no longer published, says so:
    nothing can be written for it.
--}}
<div @if (($target['analysis'] ?? null) === 'running') wire:poll.5s @endif>
<x-admin.ui.card title="The post" description="The comments are written for this post, among those already under it.">
    @if ($target['gone'])
        <x-admin.ui.inline-notice tone="warning">The post these comments were for was deleted for good, so nothing can be written for it. Delete this draft.</x-admin.ui.inline-notice>
    @else
        <div class="rg-admin-studio__stack">
            <div class="rg-admin-studio__card">
                <span class="rg-admin-studio__card-image" aria-hidden="true">
                    @if ($target['thumbnail'] !== null)
                        <img src="{{ $target['thumbnail'] }}" alt="" class="rg-admin-studio__preview-image" />
                    @else
                        <x-admin.ui.icon name="image" :size="24" />
                    @endif
                </span>
                <div class="rg-admin-studio__card-text">
                    <p class="rg-admin-studio__card-title">{{ $target['title'] }}</p>
                    <p class="rg-admin-studio__card-description">
                        <span class="rg-admin-mono">#{{ $target['id'] }}</span>
                        · {{ $target['author'] !== null ? $target['author']['name'].($target['author']['username'] !== null ? ' · @'.$target['author']['username'] : '') : 'A deleted user' }}
                        @if ($target['published'] !== null)
                            · published {{ $target['published'] }} {{ $timezone }}
                        @endif
                        · {{ $target['comments'] }} {{ $target['comments'] === 1 ? 'comment' : 'comments' }} under it
                        · <span aria-label="{{ $target['up'] }} up, {{ $target['down'] }} down">▲ {{ $target['up'] }} ▼ {{ $target['down'] }}</span>
                    </p>
                    @if ($target['ratings'] !== [])
                        <ul class="rg-admin-studio__target-ratings" aria-label="Answers to its rating questions">
                            @foreach ($target['ratings'] as $rating)
                                <li>
                                    <span class="rg-admin-studio__persona-name">{{ $rating['label'] }}</span>
                                    <span class="rg-admin-studio__muted">· {{ $rating['total'] }} {{ $rating['total'] === 1 ? 'answer' : 'answers' }}:</span>
                                    {{ implode(' · ', array_map(fn (array $option): string => $option['label'].' '.$option['count'], $rating['options'])) }}
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <div class="rg-admin-studio__chips">
                        <x-admin.ui.badge :tone="$target['member'] ? 'warning' : 'info'">{{ $target['member'] ? 'A member’s post' : 'A Content Studio post' }}</x-admin.ui.badge>
                        @unless ($target['available'])
                            <x-admin.ui.badge tone="danger">No longer published</x-admin.ui.badge>
                        @endunless
                    </div>
                </div>
                @if ($target['url'] !== null)
                    <x-admin.ui.button size="sm" icon="arrow-up-right" :href="$target['url']" target="_blank" rel="noopener">Open post</x-admin.ui.button>
                @endif
            </div>

            @unless ($target['available'])
                <x-admin.ui.inline-notice tone="warning">The post was hidden, rejected or deleted, so no comments can be written for it. Delete this draft.</x-admin.ui.inline-notice>
            @endunless

            @if ($target['available'])
                @switch ($target['analysis'])
                    @case ('running')
                    @case ('missing')
                        <x-admin.ui.inline-notice tone="info" icon="loader">
                            The post’s media is being analysed: the comments are written from the analysis.
                            @if (! $readOnly && $target['analysis'] === 'missing')
                                <x-slot:actions>
                                    <x-admin.ui.button size="sm" icon="refresh-cw" wire:click="analyse">Analyse the media</x-admin.ui.button>
                                </x-slot:actions>
                            @endif
                        </x-admin.ui.inline-notice>
                        @break
                    @case ('failed')
                        <x-admin.ui.inline-notice tone="warning">
                            The analysis of the post’s media did not finish. Comments can still be written by hand.
                            @unless ($readOnly)
                                <x-slot:actions>
                                    <x-admin.ui.button size="sm" icon="refresh-cw" wire:click="analyse(@js($target['attempt']))">Run analysis again</x-admin.ui.button>
                                </x-slot:actions>
                            @endunless
                        </x-admin.ui.inline-notice>
                        @break
                    @case ('unconfigured')
                        <x-admin.ui.inline-notice tone="info">Content Studio AI is not configured: comments can be written by hand.</x-admin.ui.inline-notice>
                        @break
                    @case ('none')
                        <x-admin.ui.inline-notice tone="info">The post has no media left to analyse: comments can be written by hand.</x-admin.ui.inline-notice>
                        @break
                @endswitch
            @endif

            <fieldset class="rg-admin-studio__fieldset" @disabled($readOnly)>
                <x-admin.ui.combobox
                    label="Language of the comments"
                    id="rg-admin-studio-language"
                    :options="$languages"
                    :value="$postLanguage"
                    search-placeholder="Search languages"
                    empty="No language matches."
                    wire:model="postLanguage"
                />
                <p class="rg-admin-hint">The post’s language unless you choose another; the comments are written in it, by personas who write it first, and a reply to a comment already there in that comment’s language. Save the draft to keep it.</p>
                @error('language')
                    <p class="rg-admin-error"><x-admin.ui.icon name="circle-alert" :size="12" />{{ $message }}</p>
                @enderror
            </fieldset>
        </div>
    @endif
</x-admin.ui.card>
</div>
