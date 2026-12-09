{{--
    Step 1 · Post, its Media & texts tab: the whole post on one page, top to
    bottom in the order it is made. First the Post card: the post's language —
    the site's languages, its default first; another one chosen says the texts
    written before are in the language they were written in — beside the
    Persona it is published as, chosen from living Personas found on the
    server, and one hint naming the language its author, commenters and voters
    are drawn by. Then, side by side on a desktop's screen — the window halved —
    and one over the other on a narrower one, the media first: its media
    (studio-plan.media) — the photo or video, what it is rated, and under it
    what the model sees of it, folded to one line — on the left, and Post text
    on the right: Generate post in its header — one button writes the post
    from its media, then its thread — how far both have got under it, then the
    title options over Final title beside the description options over Final
    description where its half is wide enough to read them side by side, one
    pair over the other where it is not. While a post is written — the first
    time or again — it looks the same: its options wait for it over
    placeholders, the media's analysis line says it is analysed, and its final
    fields are dimmed and read-only (the `rgStudioPost` store's `writing`):
    what is there may be replaced. Generate post and the options are a card of
    their own (StudioPlanTextSuggestionsCard), drawn afresh for every media in
    the places kept for them here; the final fields are this page's, so an
    option chosen lands in its field, unsaved, and stays editable, and a new
    media never takes what is typed. A language chosen is saved at once, and
    the post is written again in it once it has settled: a final title or
    description the administrator gave in the language before stays, and says
    so under its field while it holds that text. Under them, Write the thread
    again — Write the thread in the post's language, once the thread is in
    another — offered once the title, description or language changed after
    the thread was written, waiting while the post or its thread is on its way
    (the `rgStudioPost` store, which Post text's card sets), and the post's
    source address. Last, its category and tags beside the author's own
    answers to the rating questions. Nothing here is a vote: the votes are the
    Votes tab's.
--}}
@php
    // The languages the thread stands for: written in, and kept as is for since; the browser compares what is typed with what is saved.
    $threadLanguages = \Illuminate\Support\Js::from($thread['languages']);
    $otherLanguage = $thread['languages'] !== [] && ! in_array($postLanguage, $thread['languages'], true);
@endphp
<script>
    (() => {
        // Whether the post or its thread is on its way, or about to be written again — Write the thread again waits (busy) —
        // and whether the post's own request is, the final fields read-only and the analysis line waiting meanwhile
        // (writing): StudioPlanTextSuggestionsCard.
        const register = () => {
            if (! window.Alpine.store('rgStudioPost')) {
                window.Alpine.store('rgStudioPost', { busy: false, writing: false })
            }
        }

        window.Alpine ? register() : document.addEventListener('alpine:init', register)
    })()
</script>
<div class="rg-admin-studio__post">
    {{-- The post's language and its author first: what it is written in, and whom its personas are drawn from. --}}
    <x-admin.ui.card title="Post" class="rg-admin-studio__post-meta" data-testid="studio-post-meta">
        <div class="rg-admin-studio__post-meta-fields">
            <div class="rg-admin-studio__final-language">
                <div class="rg-admin-field">
                    {{--
                        Sent the moment it is chosen, as a call of its own carrying the language chosen
                        (chooseLanguage()), never as a live field: Livewire lets a live field's request take the place
                        of another still on its way, sending it again from the page as it was before — a language saved
                        twice from one version. A call waits for any request on its way, and a live search waits for
                        it; and since it carries its language, an answer arriving meanwhile never takes the choice back.
                    --}}
                    <x-admin.ui.combobox
                        label="Language"
                        id="rg-admin-studio-language"
                        :options="$languages"
                        :value="$postLanguage"
                        search-placeholder="Search languages"
                        empty="No language matches."
                        wire:model="postLanguage"
                        x-on:choose="$wire.chooseLanguage($event.detail.value)"
                    />
                    @error('language')
                        <p class="rg-admin-error"><x-admin.ui.icon name="circle-alert" :size="12" />{{ $message }}</p>
                    @enderror
                </div>
            </div>
            <div class="rg-admin-studio__final-author">
                {{--
                    The Persona the post is published as: the chosen one on a trigger,
                    the others found from a search in a panel under it — or over it,
                    when the bar at the window's foot leaves more room there.
                --}}
                <div
                    class="rg-admin-field"
                    x-data="{
                        open: false,
                        upward: false,
                        room: 380,
                        toggle() {
                            if (! this.open) {
                                const box = this.$refs.trigger.getBoundingClientRect()
                                const ceiling = Math.max(0, ...[...document.querySelectorAll('[data-admin-ceiling]')].map((bar) => bar.getBoundingClientRect().bottom))
                                const floor = Math.min(window.innerHeight, ...[...document.querySelectorAll('[data-admin-floor]')].map((bar) => bar.getBoundingClientRect().top))
                                const below = floor - box.bottom - 16
                                const above = box.top - ceiling - 16

                                this.upward = below < 380 && above > below
                                this.room = Math.max(160, Math.min(380, this.upward ? above : below))
                            }

                            this.open = ! this.open

                            if (this.open) {
                                this.$nextTick(() => document.getElementById('rg-admin-studio-author-search')?.focus())
                            }
                        },
                    }"
                    x-on:keydown.escape="if (open) { open = false; $refs.trigger.focus() }"
                    x-on:click.outside="open = false"
                >
                    <span class="rg-admin-label" id="rg-admin-studio-author-label">Post author</span>
                    <div class="rg-admin-studio__author-anchor">
                        <button
                            type="button"
                            class="rg-admin-studio__author-trigger"
                            x-ref="trigger"
                            aria-labelledby="rg-admin-studio-author-label rg-admin-studio-author-chosen"
                            aria-controls="rg-admin-studio-author-panel"
                            aria-expanded="false"
                            x-bind:aria-expanded="open ? 'true' : 'false'"
                            x-on:click="toggle()"
                        >
                            <span class="rg-admin-avatar rg-admin-avatar--md" aria-hidden="true">
                                @if ($author !== null && $author['avatar'] !== null)
                                    <img src="{{ $author['avatar'] }}" alt="" class="rg-admin-avatar__image" />
                                @elseif ($author !== null && $author['initials'] !== '')
                                    {{ $author['initials'] }}
                                @else
                                    <x-admin.ui.icon name="user" :size="14" />
                                @endif
                            </span>
                            <span class="rg-admin-table__stack" id="rg-admin-studio-author-chosen">
                                @if ($author !== null)
                                    <span class="rg-admin-table__name rg-admin-table__ellipsis">{{ $author['name'] }}</span>
                                    @if ($author['username'] !== null)
                                        <span class="rg-admin-table__meta rg-admin-table__meta--small rg-admin-table__ellipsis">{{ '@'.$author['username'] }}</span>
                                    @endif
                                @else
                                    <span class="rg-admin-studio__empty">No author selected</span>
                                @endif
                            </span>
                            @if ($author !== null && $author['status'] !== null)
                                <x-admin.ui.badge :tone="$author['status']['tone']" :dot="$author['status']['dot']">{{ $author['status']['label'] }}</x-admin.ui.badge>
                            @endif
                            <x-admin.ui.icon name="chevrons-up-down" :size="16" class="rg-admin-studio__author-chevron" />
                        </button>

                        <div
                            class="rg-admin-studio__author-panel"
                            id="rg-admin-studio-author-panel"
                            x-show="open"
                            x-cloak
                            x-bind:class="{ 'rg-admin-studio__author-panel--up': upward }"
                            x-bind:style="{ maxHeight: `${room}px` }"
                        >
                            <x-admin.ui.search-field
                                label="Find a persona"
                                placeholder="Search personas by username or name"
                                name="authorSearch"
                                id="rg-admin-studio-author-search"
                                :value="$authorSearch"
                                wire:model.live.debounce.300ms="authorSearch"
                            />
                            @if ($authorChoices !== [])
                                <ul class="rg-admin-studio__choices" aria-label="Personas to choose">
                                    @foreach ($authorChoices as $choice)
                                        <li wire:key="studio-plan-author-{{ $choice['id'] }}">
                                            <button type="button" class="rg-admin-studio__choice" wire:click="chooseAuthor({{ $choice['id'] }})" x-on:click="open = false; $refs.trigger.focus()">
                                                <span class="rg-admin-avatar rg-admin-avatar--md" aria-hidden="true">
                                                    @if ($choice['avatar'] !== null)
                                                        <img src="{{ $choice['avatar'] }}" alt="" class="rg-admin-avatar__image" loading="lazy" />
                                                    @else
                                                        {{ $choice['initials'] }}
                                                    @endif
                                                </span>
                                                <span class="rg-admin-table__stack">
                                                    <span class="rg-admin-table__name rg-admin-table__ellipsis">{{ $choice['name'] }}</span>
                                                    <span class="rg-admin-table__meta rg-admin-table__meta--small rg-admin-table__ellipsis">{{ '@'.$choice['username'] }}@if ($choice['languages'] !== []) · {{ implode(', ', $choice['languages']) }}@endif @if ($choice['problem'] === 'restricted') · can’t publish while restricted @endif</span>
                                                </span>
                                                <x-admin.ui.badge :tone="$choice['status']['tone']" :dot="$choice['status']['dot']">{{ $choice['status']['label'] }}</x-admin.ui.badge>
                                                <span class="rg-admin-sr-only">— choose as the author</span>
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="rg-admin-hint">{{ trim($authorSearch) !== '' ? 'No persona matches.' : 'No other persona to choose. Personas are made in Moderation › Personas.' }}</p>
                            @endif
                            <div class="rg-admin-studio__author-panel-footer">
                                <x-admin.ui.button size="sm" variant="ghost" icon="shuffle" wire:click="pickRandomAuthor" x-on:click="open = false; $refs.trigger.focus()">Pick at random</x-admin.ui.button>
                                @if ($author !== null)
                                    <x-admin.ui.button size="sm" variant="ghost" wire:click="clearAuthor" x-on:click="open = false; $refs.trigger.focus()">Clear author</x-admin.ui.button>
                                @endif
                            </div>
                        </div>
                    </div>

                    @if ($author !== null && $author['problem'] === 'deleted')
                        <x-admin.ui.inline-notice tone="warning">The author’s account was deleted. Choose another persona, or no author, to save this draft.</x-admin.ui.inline-notice>
                    @elseif ($author !== null && $author['problem'] === 'not_persona')
                        <x-admin.ui.inline-notice tone="warning">This account is no longer a persona. Choose another one, or no author, to save this draft.</x-admin.ui.inline-notice>
                    @elseif ($author !== null && $author['problem'] === 'restricted')
                        <x-admin.ui.inline-notice tone="warning">This persona cannot publish while restricted.</x-admin.ui.inline-notice>
                    @else
                        <p class="rg-admin-hint">The persona this post is published as.</p>
                    @endif
                    @error('authorUserId')
                        <p class="rg-admin-error"><x-admin.ui.icon name="circle-alert" :size="12" />{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </div>
        <p class="rg-admin-hint rg-admin-studio__post-meta-hint" data-testid="studio-language-hint">The post is written in {{ $postLanguageName }}, and its author, commenters and voters are drawn from the personas whose own language it is, then from those who write it besides — others only when none is left.</p>
    </x-admin.ui.card>

    {{--
        The media and the post's text, side by side on a desktop's screen and
        one over the other on a narrower one, the media first, in reading and
        keyboard order alike.
    --}}
    <div class="rg-admin-studio__post-pair" data-testid="studio-post-pair">
    @include('filament.pages.studio-plan.media')

    {{--
        Post text: Generate post in the header and how far it has got under it,
        then the title options over Final title beside the description options
        over Final description. The options are drawn by
        StudioPlanTextSuggestionsCard in the places kept for them (wire:ignore,
        so a redraw of this page leaves them be); the final fields stay this
        page's own.
    --}}
    <section class="rg-admin-card rg-admin-studio__post-text" aria-labelledby="rg-admin-studio-post-text-title" data-testid="studio-post-text">
        <div class="rg-admin-card__header rg-admin-card__header--aside rg-admin-studio__post-text-header">
            <div class="rg-admin-card__heading">
                <h2 id="rg-admin-studio-post-text-title" class="rg-admin-card__title">Post text</h2>
                <p class="rg-admin-card__description">Pick any title and any description; they don’t come in pairs. Both fields stay editable, and nothing is saved until Save draft.</p>
            </div>
            <div id="rg-admin-studio-post-generate" class="rg-admin-studio__post-text-action" wire:ignore></div>
        </div>
        <div id="rg-admin-studio-post-progress" class="rg-admin-studio__post-text-progress" wire:ignore></div>
        <div class="rg-admin-card__body rg-admin-studio__post-text-columns">
            <div class="rg-admin-studio__post-text-column" data-texts="titles">
                <div id="rg-admin-studio-title-options" class="rg-admin-studio__post-text-options" wire:ignore></div>
                {{-- Dimmed and read-only while a post is written: it may be replaced when it lands. --}}
                <div class="rg-admin-studio__final-title" x-data x-bind:class="{ 'rg-admin-studio__final--writing': Boolean($store.rgStudioPost?.writing) }" data-testid="studio-final-title">
                    <x-admin.ui.textarea
                        label="Final title"
                        id="rg-admin-studio-title"
                        :value="$postTitle"
                        :rows="2"
                        :limit="$limits['title']"
                        :required="false"
                        placeholder="Choose a title or write one…"
                        hint="{{ $limits['titleMin'] }} to {{ $limits['title'] }} characters. A draft may leave it empty for now."
                        :error="$errors->first('title') ?: null"
                        wire:model="postTitle"
                        x-bind:readonly="Boolean($store.rgStudioPost?.writing)"
                        x-bind:aria-busy="Boolean($store.rgStudioPost?.writing) ? 'true' : 'false'"
                    />
                    @include('filament.pages.studio-plan.own-text', ['field' => 'title', 'model' => 'postTitle', 'noun' => 'title'])
                </div>
            </div>
            <div class="rg-admin-studio__post-text-column" data-texts="descriptions">
                <div id="rg-admin-studio-description-options" class="rg-admin-studio__post-text-options" wire:ignore></div>
                <div class="rg-admin-studio__final-description" x-data x-bind:class="{ 'rg-admin-studio__final--writing': Boolean($store.rgStudioPost?.writing) }" data-testid="studio-final-description">
                    <x-admin.ui.textarea
                        label="Final description"
                        id="rg-admin-studio-description"
                        :value="$postDescription"
                        :rows="4"
                        :limit="$limits['description']"
                        :required="false"
                        placeholder="Choose a description or write one…"
                        :error="$errors->first('description') ?: null"
                        wire:model="postDescription"
                        x-bind:readonly="Boolean($store.rgStudioPost?.writing)"
                        x-bind:aria-busy="Boolean($store.rgStudioPost?.writing) ? 'true' : 'false'"
                    />
                    @include('filament.pages.studio-plan.own-text', ['field' => 'description', 'model' => 'postDescription', 'noun' => 'description'])
                </div>
            </div>
        </div>
        <div class="rg-admin-card__body rg-admin-studio__post-text-more">
            @if ($thread['has'])
                {{--
                    The thread was written for other texts, or in another language, than the post has —
                    as saved, or as typed and not saved yet: written again only when asked.
                --}}
                <div
                    class="rg-admin-studio__final-thread"
                    {{-- Drawn afresh with every version, so what it compares with is the plan's as it is now. --}}
                    wire:key="studio-thread-stale-{{ $lockVersion }}-{{ implode('-', $thread['languages']) }}-{{ $thread['staleTexts'] ? 'stale' : 'fresh' }}"
                    x-data="{ languages: {{ $threadLanguages }} }"
                    x-show="{{ $thread['staleTexts'] ? 'true' : 'false' }}
                        || (languages.length > 0 && ! languages.includes($wire.postLanguage))
                        || String($wire.postTitle ?? '').trim() !== ($wire.saved?.title ?? '')
                        || String($wire.postDescription ?? '').trim() !== ($wire.saved?.description ?? '')"
                    @unless ($thread['staleTexts'] || $otherLanguage) x-cloak @endunless
                    data-testid="studio-thread-stale"
                >
                    <x-admin.ui.inline-notice tone="info">
                        @if ($otherLanguage && $thread['untouched'])
                            The thread was written in {{ implode(' and ', array_map(fn (string $code): string => \App\Support\StudioAi\StudioLanguage::name($code), $thread['languages'])) }}, and the post is in {{ $postLanguageName }} now. Nobody changed it since, so the thread written again with the post in {{ $postLanguageName }} takes its place.
                        @elseif ($otherLanguage)
                            The thread was written in {{ implode(' and ', array_map(fn (string $code): string => \App\Support\StudioAi\StudioLanguage::name($code), $thread['languages'])) }}, and the post is in {{ $postLanguageName }} now. It was changed since it was written, so it isn’t replaced by itself.
                        @else
                            The thread was written for an earlier title, description or language. It isn’t written again by itself.
                        @endif
                        <x-slot:actions>
                            {{-- Waits while the post or its thread is on its way (the rgStudioPost store). --}}
                            <x-admin.ui.button size="sm" icon="refresh-cw" wire:click="writeThreadAgain" wire:loading.attr="disabled" wire:target="writeThreadAgain,confirmThread" x-bind:disabled="Boolean($store.rgStudioPost?.busy)" data-testid="studio-write-thread">{{ $otherLanguage ? 'Write the thread in '.$postLanguageName : 'Write the thread again' }}</x-admin.ui.button>
                        </x-slot:actions>
                    </x-admin.ui.inline-notice>
                </div>
            @endif
            <div class="rg-admin-studio__final-source">
                <x-admin.ui.text-field
                    label="Source URL"
                    id="rg-admin-studio-source-url"
                    type="url"
                    icon="link"
                    :value="$sourceUrl"
                    :required="false"
                    placeholder="https://example.com/where-it-came-from"
                    hint="Where the post’s content comes from, shown with the post. Separate from the link a photo is imported from."
                    :error="$errors->first('sourceUrl') ?: null"
                    maxlength="{{ $limits['sourceUrl'] }}"
                    autocomplete="off"
                    wire:model="sourceUrl"
                />
            </div>
        </div>

        <livewire:admin.studio-plan-text-suggestions-card
            :plan-id="$analysisPlanId"
            :image-asset-id="$analysisImageId"
            :after-media="$afterMedia"
            :page-key="$pageKey"
            :wire:key="'studio-plan-text-suggestions-'.$analysisPlanId.'-'.($analysisImageId ?? 'none')"
        />
    </section>
    </div>

    <div class="rg-admin-studio__columns">
        <x-admin.ui.card title="Category and tags">
            <div class="rg-admin-studio__stack">
                <div class="rg-admin-field">
                    <x-admin.ui.combobox label="Category" id="rg-admin-studio-category" :options="$categories" :value="$categoryId" search-placeholder="Search categories" empty="No category matches." wire:model="categoryId" />
                    @error('categoryId')
                        <p class="rg-admin-error"><x-admin.ui.icon name="circle-alert" :size="12" />{{ $message }}</p>
                    @enderror
                </div>

                <div class="rg-admin-field">
                    <div class="rg-admin-field__head">
                        <span class="rg-admin-label" id="rg-admin-studio-tags-label">Tags</span>
                        <span class="rg-admin-field__counter">{{ count($tags['chosen']) }} / {{ $limits['tags'] }}</span>
                    </div>
                    @if ($tags['chosen'] !== [])
                        <ul class="rg-admin-studio__chips" aria-labelledby="rg-admin-studio-tags-label">
                            @foreach ($tags['chosen'] as $tag)
                                <li class="rg-admin-filter-chip" wire:key="studio-plan-tag-{{ $tag['id'] }}">
                                    {{ $tag['name'] }}
                                    <button type="button" class="rg-admin-filter-chip__remove" aria-label="Remove tag {{ $tag['name'] }}" wire:click="removeTag({{ $tag['id'] }})">
                                        <x-admin.ui.icon name="x" :size="12" />
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="rg-admin-hint">No tags yet.</p>
                    @endif
                    @if ($tags['full'])
                        <p class="rg-admin-hint">{{ $limits['tags'] }} tags chosen, the most a post carries. Remove one to add another.</p>
                    @else
                        <x-admin.ui.search-field
                            label="Search tags"
                            placeholder="Search tags"
                            name="tagSearch"
                            id="rg-admin-studio-tag-search"
                            :value="$tagSearch"
                            wire:model.live.debounce.300ms="tagSearch"
                        />
                        @if ($tags['offered'] !== [])
                            <ul class="rg-admin-studio__chips" aria-label="Tags to add">
                                @foreach ($tags['offered'] as $tag)
                                    <li wire:key="studio-plan-offered-tag-{{ $tag['id'] }}">
                                        <button type="button" class="rg-admin-studio__chip-add" wire:click="addTag({{ $tag['id'] }})">
                                            <x-admin.ui.icon name="plus" :size="12" />{{ $tag['name'] }}<span class="rg-admin-sr-only"> — add tag</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="rg-admin-hint">{{ trim($tagSearch) !== '' ? 'No tag matches. Tags are created in Content › Tags.' : 'Every tag is chosen.' }}</p>
                        @endif
                    @endif
                    @if ($errors->has('tagIds') || $errors->has('tagIds.*'))
                        <p class="rg-admin-error"><x-admin.ui.icon name="circle-alert" :size="12" />{{ $errors->first('tagIds') ?: $errors->first('tagIds.*') }}</p>
                    @endif
                </div>
            </div>
        </x-admin.ui.card>
        <x-admin.ui.card title="The author’s answers" description="The answers the author gives to the post’s rating questions, shown as theirs. They are not votes.">
            <div class="rg-admin-studio__stack">
                @forelse ($ratingGroups as $group)
                    <x-admin.ui.combobox
                        :label="$group['label'].($group['inactive'] ? ' · inactive' : '')"
                        id="rg-admin-studio-answer-{{ $group['id'] }}"
                        :options="$group['options']"
                        :value="$authorAnswers[$group['id']] ?? ''"
                        search-placeholder="Search answers"
                        empty="No answer matches."
                        wire:model="authorAnswers.{{ $group['id'] }}"
                        wire:key="studio-plan-answer-{{ $group['id'] }}"
                    />
                @empty
                    <p class="rg-admin-hint">No rating group is active, so there is nothing to answer.</p>
                @endforelse
                @if ($errors->has('authorAnswerOptionIds') || $errors->has('authorAnswerOptionIds.*'))
                    <p class="rg-admin-error"><x-admin.ui.icon name="circle-alert" :size="12" />{{ $errors->first('authorAnswerOptionIds') ?: $errors->first('authorAnswerOptionIds.*') }}</p>
                @endif
            </div>
        </x-admin.ui.card>
    </div>
</div>
