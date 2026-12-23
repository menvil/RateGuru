@php
    /*
     * One publication's editor (CreateStudioPlan, EditStudioPlan). The header
     * band with what the plan is, and its three steps — Post, Discussion,
     * Publication — which only change what is on screen; the Post step has
     * two tabs, Media & texts and Votes. Under it the step on screen, and the
     * footer kept at the foot of the window: Back, where the editor is, and
     * Continue, held back only while a photo is on its way.
     *
     * The browser counts what is unsaved from the draft against `saved`
     * (filament.pages.editor.script) and asks before a page with unsaved
     * changes is left; moving between steps is never a change, and neither
     * is the photo, which is saved the moment it is chosen. Leaving the
     * Discussion step with its comment votes not saved asks first whether to
     * save or discard them, and goes on once that is done; so does leaving
     * the post's votes, the Post step's Votes tab.
     *
     * A boost (`$target`) has no post of its own: its Post step's first tab,
     * Post, shows the post it targets as it is now, read only, and its Votes
     * tab is the same post votes editor, on that post; then Discussion and
     * Publication, under the card of its post. An editor drawn
     * before somebody else's save, of a plan deleted meanwhile or of one past
     * its Draft holds Save back and says so. Once a photo has made a new
     * publication's Draft, the top bar's Create draft becomes Save draft.
     */
    $draft = '{
        title: $wire.postTitle,
        description: $wire.postDescription,
        language: $wire.postLanguage,
        sourceUrl: $wire.sourceUrl,
        authorUserId: $wire.authorUserId,
        categoryId: $wire.categoryId,
        tagIds: Object.values($wire.tagIds ?? {}).map(Number).sort((a, b) => a - b).join(\',\'),
        authorAnswers: Object.values($wire.authorAnswers ?? {}).filter((option) => option !== \'\' && option !== null).map(Number).sort((a, b) => a - b).join(\',\'),
        publicationMode: $wire.publicationMode,
        publishAt: $wire.publicationMode === \'at_date\' ? $wire.publishAt : \'\',
    }';
    // One line: Alpine reads a handler that starts with `if` as a statement
    // only when its condition closes on the first line.
    $draft = (string) preg_replace('/\s+/', ' ', $draft);
    $blocked = $creating ? 'false' : '$wire.stale || $wire.gone || $wire.closed';
    $saveLabel = $creating ? "\$wire.planId ? 'Save draft' : null" : 'null';
    $title = $creating ? 'New publication' : ($plan['title'] ?? 'Publication');
    $stepKeys = array_column($steps, 'key');
    // Leaving the Discussion step with comment votes not saved asks first (StudioPlanDiscussionVotesEditor).
    // Leaving the Post step with a post votes change not saved asks first too (StudioPlanPostVotesEditor): Continue from its first tab and Back from its votes stay on the step, and Back goes nowhere from its first tab.
    $leavesPost = fn (string $to): string => match ($to) {
        'next' => "\$wire.postTab === 'votes'",
        'previous', 'post' => 'false',
        default => 'true',
    };
    $leave = fn (string $to, string $go): string => ($to !== 'discussion' ? "\$wire.step === 'discussion' && \$store.rgCommentVotes?.unsaved ? \$dispatch('".\App\Livewire\Admin\StudioPlanDiscussionVotesEditor::LEAVE_EVENT."', { step: '{$to}' }) : " : '')
        ."(\$wire.step === 'post' && \$store.rgPostVotes?.unsaved && ({$leavesPost($to)}) ? \$dispatch('".\App\Livewire\Admin\StudioPlanPostVotesEditor::LEAVE_EVENT."', { step: '{$to}' }) : \$wire.{$go})";
    // The first place is the Post step's first tab — Back from its Votes goes to it — a boost's as a publication's.
    $first = $step === $stepKeys[0] && $postTab === 'texts';
    // The post votes editor is on screen on the Post step's Votes tab.
    $votesShown = $step === 'post' && $postTab === 'votes';
    $last = $step === end($stepKeys);
@endphp

<div
    class="rg-admin rg-admin-screen rg-admin-studio"
    x-data
    {{-- Dates are shown and typed in the administrator's own time zone, as the browser says it (AdminTimeZone). --}}
    x-init="(() => { let zone = ''; try { zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '' } catch (e) {} if (zone && zone !== @js($timezone)) $wire.useZone(zone) })()"
    x-effect="$store.adminEditor.changes = rgAdminEditorChanges({{ $draft }}, $wire.saved); $store.adminEditor.authorUserId = String($wire.authorUserId ?? ''); $store.adminEditor.blocked = {{ $blocked }}; $store.adminEditor.saveLabel = {{ $saveLabel }}"
    x-on:beforeunload.window="if (rgAdminEditorChanges({{ $draft }}, $wire.saved) > 0) { $event.preventDefault(); $event.returnValue = '' }"
>
    @include('filament.pages.editor.script')

    <section class="rg-admin-page-header rg-admin-studio__header" aria-labelledby="rg-admin-studio-plan-title">
        <div class="rg-admin-page-header__text">
            <div class="rg-admin-studio__title-row">
                <h1 id="rg-admin-studio-plan-title" class="rg-admin-page-header__title">{{ $title }}</h1>
                @if (! $creating && $plan !== null)
                    <x-admin.ui.badge :tone="$plan['state']['tone']" :dot="$plan['state']['dot']">{{ $plan['state']['label'] }}</x-admin.ui.badge>
                @endif
            </div>
            <p class="rg-admin-page-header__description rg-admin-studio__meta">
                @if ($creating || $plan === null)
                    <span>Choose a photo, write the post and choose when it is to be published. Saving the draft publishes nothing.</span>
                @elseif (($target ?? null) !== null)
                    <span class="rg-admin-mono">#{{ $plan['id'] }}</span>
                    <span>· Comments by personas for a published post. Saving the draft publishes nothing.</span>
                @else
                    <span class="rg-admin-mono">#{{ $plan['id'] }}</span>
                    @if ($plan['created'] !== null)
                        <span>· Created {{ $plan['created'] }}{{ $plan['createdBy'] !== null ? ' by '.$plan['createdBy'] : '' }}</span>
                    @endif
                    @if ($plan['updated'] !== null)
                        <span>· Saved {{ $plan['updated'] }}</span>
                    @endif
                @endif
            </p>
        </div>
        @if (! $creating && $plan !== null && ! $readOnly)
            <x-admin.ui.button icon="trash-2" wire:click="askToDelete">Delete draft</x-admin.ui.button>
        @endif

        <nav class="rg-admin-studio__steps" aria-label="Editor steps">
            @foreach ($steps as $index => $item)
                <button
                    type="button"
                    @class(['rg-admin-studio__step', 'rg-admin-studio__step--current' => $item['key'] === $step])
                    @if ($item['key'] === $step) aria-current="step" @endif
                    x-on:click="{{ $leave($item['key'], "goToStep('{$item['key']}')") }}"
                >
                    <span class="rg-admin-studio__step-number" aria-hidden="true">{{ $index + 1 }}</span>
                    <span class="rg-admin-studio__step-text">
                        <span class="rg-admin-studio__step-label">{{ $item['label'] }}</span>
                        <span class="rg-admin-studio__step-caption">{{ $item['caption'] }}</span>
                    </span>
                </button>
            @endforeach
        </nav>
    </section>

    <div class="rg-admin-screen__body rg-admin-studio__body">
        @if (! $creating && $gone)
            <x-admin.ui.inline-notice tone="warning">
                This draft was deleted, so nothing here can be saved any more.
                <x-slot:actions>
                    <x-admin.ui.button size="sm" icon="arrow-left" :href="\App\Filament\Resources\StudioPlans\Pages\ListStudioPlans::getUrl()">Back to publications</x-admin.ui.button>
                </x-slot:actions>
            </x-admin.ui.inline-notice>
        @elseif (! $creating && $closed)
            <x-admin.ui.inline-notice tone="info">
                This plan is no longer a draft, so it can’t be edited here.
            </x-admin.ui.inline-notice>
        @elseif (! $creating && $stale)
            <x-admin.ui.inline-notice tone="warning">
                Someone saved this draft after you opened it. Reload to see their changes; what you typed here is replaced.
                <x-slot:actions>
                    <x-admin.ui.button size="sm" icon="refresh-cw" wire:click="reload">Reload</x-admin.ui.button>
                </x-slot:actions>
            </x-admin.ui.inline-notice>
        @endif

        {{-- Comments for a published post: the post they are for, over every step. --}}
        @if (($target ?? null) !== null)
            @include('filament.pages.studio-plan.target')
        @endif

        <fieldset class="rg-admin-studio__step-body" @disabled($readOnly) aria-labelledby="rg-admin-studio-step-title">
            <h2 id="rg-admin-studio-step-title" class="rg-admin-sr-only">Step {{ $stepNumber }} of {{ $stepCount }}: {{ $stepLabel }}</h2>
            @if ($step === 'post')
                <x-admin.ui.tabs label="Post" :active="$postTab" class="rg-admin-studio__post-tabs" :items="[
                    ['id' => 'texts', 'label' => ($target ?? null) !== null ? 'Post' : 'Media & texts', 'attributes' => ['wire:click' => 'showPostTab(\'texts\')']],
                    ['id' => 'votes', 'label' => 'Votes', 'attributes' => ['wire:click' => 'showPostTab(\'votes\')']],
                ]" />
            @endif
            {{--
                Always drawn, hidden but on the Post step's Media & texts tab: a photo on its way up, and
                Generate post with the thread it waits for, live as long as the page.
            --}}
            @if (($target ?? null) === null)
                <div class="rg-admin-studio__post-texts" @if ($step !== 'post' || $postTab !== 'texts') hidden @endif>
                    @include('filament.pages.studio-plan.post')
                </div>
            @elseif ($step === 'post' && $postTab === 'texts')
                {{-- A boost's Post tab: the post it targets as it is now, read only, so drawn only while on screen. --}}
                @include('filament.pages.studio-plan.target-post')
            @endif
            {{-- Always drawn, hidden but on the Post step's Votes tab: its settings and its draw live as long as the page. --}}
            <div class="rg-admin-studio__votes-step" @if (! $votesShown) hidden @endif>
                @include('filament.pages.studio-plan.votes')
            </div>
            {{-- Always drawn, hidden on the other steps: its settings, and a generation it waits for, live as long as the page. --}}
            <div class="rg-admin-studio__discussion-step" @if ($step !== 'discussion') hidden @endif>
                @include('filament.pages.studio-plan.discussion')
            </div>
        </fieldset>

        {{-- Outside the step's fieldset: on a plan past its Draft, its Action plan's own controls still work. --}}
        @if ($step === 'publication')
            @include('filament.pages.studio-plan.publication')
        @endif
    </div>

    {{-- Kept at the window's foot, so a popover near it opens upward instead (`data-admin-floor`). --}}
    <div
        class="rg-admin-studio__footer"
        data-admin-floor
        x-data="{
            busy: false,
            get unsaved() { return $store.adminEditor?.changes > 0 || Boolean($store.rgPostVotes?.unsaved) || Boolean($store.rgCommentVotes?.unsaved) },
        }"
        x-on:rg-studio-photo-phase.window="busy = ($event.detail?.phase ?? '') !== ''"
    >
        <x-admin.ui.button icon="arrow-left" :disabled="$first" x-on:click="{{ $leave('previous', 'previousStep()') }}">Back</x-admin.ui.button>
        <span class="rg-admin-studio__position">Step {{ $stepNumber }} of {{ $stepCount }} · {{ $stepLabel }}</span>
        <span class="rg-admin-studio__reason">
            <span x-show="busy" x-cloak role="status">Wait for the photo or video to finish uploading.</span>
            @if ($last && ! $readOnly)
                @if ($creating || $planId === 0)
                    <span role="status">Save the draft before approving it.</span>
                @elseif (! $publication['approvable'])
                    <span role="status">Fix what stops the plan before approving it.</span>
                @else
                    <span x-show="! busy && unsaved" x-cloak role="status">Save your changes before approving.</span>
                @endif
            @endif
        </span>
        @unless ($last)
            <x-admin.ui.button variant="primary" trailing-icon="arrow-right" x-bind:disabled="busy" x-on:click="{{ $leave('next', 'nextStep()') }}">Continue</x-admin.ui.button>
        @elseif (! $readOnly)
            {{-- Review and confirm: the approval, asked first (EditStudioPlan::askToApprove()); never with anything unsaved on the page. --}}
            <x-admin.ui.button
                variant="primary"
                icon="clipboard-check"
                :disabled="$creating || $planId === 0 || ! $publication['approvable']"
                x-bind:disabled="{{ $creating || $planId === 0 || ! $publication['approvable'] ? 'true' : 'busy || unsaved' }}"
                wire:click="askToApprove"
                wire:loading.attr="disabled"
            >Review and confirm</x-admin.ui.button>
        @endunless
    </div>

    @if (! $creating && $confirmingDelete && $plan !== null)
        @include('filament.pages.studio-plans.confirmation', ['plan' => ['id' => $plan['id'], 'title' => $plan['title']]])
    @endif

    @if ($confirmingThread)
        <x-admin.ui.confirm-dialog title="Write the thread again?" tone="warning" icon="refresh-cw" id="rg-admin-studio-thread-replace" x-on:dismiss="$wire.closeThreadConfirmation()">
            A new thread is written for the post as it is saved — your changes are saved first — and replaces every comment: its text, persona and timing.
            <x-slot:details>
                <ul class="rg-admin-dialog-facts">
                    <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="message-square" :size="16" />{{ $thread['comments'] }} current {{ $thread['comments'] === 1 ? 'comment is' : 'comments are' }} replaced</li>
                    <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="sparkles" :size="16" />One request to OpenAI, a paid request</li>
                </ul>
            </x-slot:details>
            <x-slot:actions>
                <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
                <x-admin.ui.button variant="primary" icon="refresh-cw" x-on:click="hide(); $wire.confirmThread()">Write the thread again</x-admin.ui.button>
            </x-slot:actions>
        </x-admin.ui.confirm-dialog>
    @endif

    @if (! $creating && ($confirmingApproval ?? false) && $plan !== null && $publication['summary'] !== null)
        @include('filament.pages.studio-plan.approval', ['summary' => $publication['summary'], 'executorOn' => $publication['executorOn']])
    @endif
</div>
