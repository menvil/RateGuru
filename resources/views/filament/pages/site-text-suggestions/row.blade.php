@php
    /*
     * One suggestion: its language, its line, what the line read and what is
     * proposed — as accepted, once it is — why and by whom, and what can be
     * done with it here. A suggestion whose line a release changed since says
     * so: accepting it closes it as outdated.
     */
    $status = $row['status'];
@endphp

<div class="rg-admin-table__row" role="row" wire:key="suggestion-{{ $row['id'] }}" data-suggestion="{{ $row['id'] }}">
    <div class="rg-admin-table__cell" role="cell">
        <span class="rg-admin-site-text__key">{{ $row['locale'] }}</span>
        <span class="rg-admin-table__meta">{{ $row['language'] }}</span>
    </div>

    <div class="rg-admin-table__cell" role="cell">
        @if ($row['area'] !== null)
            <x-admin.ui.badge tone="outline">{{ $row['area'] }}</x-admin.ui.badge>
        @endif
        <span class="rg-admin-site-text__key">{{ $row['key'] }}</span>
        @if ($row['english'] !== null)
            <span class="rg-admin-table__meta" lang="en">{{ $row['english'] }}</span>
        @endif
        @if ($row['siteTextsUrl'] !== null)
            <a href="{{ $row['siteTextsUrl'] }}" class="rg-admin-link rg-admin-link--quiet">In Site texts<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></a>
        @endif
    </div>

    @if ($row['question'])
        <div class="rg-admin-table__cell" role="cell">
            <x-admin.ui.badge tone="info">Question</x-admin.ui.badge>
            <p class="rg-admin-site-text__question">{{ $row['why'] }}</p>
            <span class="rg-admin-table__meta">The line reads: <span lang="{{ $row['locale'] }}" dir="{{ $row['direction'] }}">{!! \App\Filament\Pages\SiteTextsPage::marked(str_replace('|', ' | ', $row['current'] === '' ? '—' : $row['current'])) !!}</span></span>
            @if ($row['answer'] !== null)
                <span class="rg-admin-table__meta rg-admin-site-text__answer">Answer: {{ $row['answer'] }}</span>
            @endif
        </div>
    @else
        <div class="rg-admin-table__cell" role="cell">
            <div class="rg-admin-site-text__change" lang="{{ $row['locale'] }}" dir="{{ $row['direction'] }}">
                <del><span class="rg-admin-sr-only">Now: </span>{!! \App\Filament\Pages\SiteTextsPage::marked(str_replace('|', ' | ', $row['current'] === '' ? '—' : $row['current'])) !!}</del>
                <ins><span class="rg-admin-sr-only">Suggested: </span>{!! \App\Filament\Pages\SiteTextsPage::marked(str_replace('|', ' | ', $row['accepted'] ?? $row['proposed'])) !!}</ins>
            </div>
            @if ($row['accepted'] !== null && $row['accepted'] !== $row['proposed'])
                <span class="rg-admin-table__meta">Edited when accepted; suggested: {{ str_replace('|', ' | ', $row['proposed']) }}</span>
            @endif
            @if ($row['outdated'])
                <x-admin.ui.inline-notice tone="warning">A release changed this line since it was suggested. Accepting closes it as outdated.</x-admin.ui.inline-notice>
            @endif
        </div>
    @endif

    <div class="rg-admin-table__cell" role="cell">
        <span>{{ $row['question'] ? '—' : ($row['why'] ?? '—') }}</span>
        <span class="rg-admin-table__meta">{{ $row['author'] ?? 'Someone' }} · {{ $row['when'] }}</span>
        @if ($row['fromAi'])
            <span class="rg-admin-table__meta"><x-admin.ui.icon name="sparkles" :size="12" /> From an AI draft</span>
        @endif
    </div>

    <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell">
        @if ($tab === 'waiting' && $row['question'])
            @if ($this->answering === $row['id'])
                <div class="rg-admin-site-text__decision">
                    <x-admin.ui.textarea label="Answer (the translator reads this)" id="rg-admin-suggestion-answer-{{ $row['id'] }}" rows="3" :value="$answer" :limit="\App\Actions\Translations\AnswerSiteTextQuestionAction::LIMIT" wire:model="answer" x-init="$nextTick(() => $el.focus())" :error="$errors->first('answer') ?: null" />
                    @if ($row['note'] !== null)
                        <span class="rg-admin-table__meta rg-admin-site-text__answer">The line’s note now: {{ $row['note'] }}</span>
                    @endif
                    {{-- A line the release took out has nowhere to keep a note. --}}
                    @unless ($row['lineGone'])
                        <x-admin.ui.checkbox :label="$row['note'] === null ? 'Keep it as the line’s note, for every translator in every language' : 'Replace the line’s note with it, for every translator in every language'" id="rg-admin-suggestion-note-{{ $row['id'] }}" :checked="$keepAsNote" wire:model="keepAsNote" />
                    @endunless
                    <div class="rg-admin-site-text__decision-actions">
                        <x-admin.ui.button size="sm" variant="ghost" wire:click="cancel">Cancel</x-admin.ui.button>
                        <x-admin.ui.button size="sm" variant="primary" wire:click="answerQuestion" wire:loading.attr="disabled" wire:target="answerQuestion">Send answer</x-admin.ui.button>
                    </div>
                </div>
            @else
                <div class="rg-admin-site-text__decision-actions">
                    <x-admin.ui.button size="sm" variant="primary" wire:click="startAnswer({{ $row['id'] }})">Answer<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></x-admin.ui.button>
                </div>
            @endif
        @elseif ($tab === 'waiting')
            @if ($this->editing === $row['id'])
                <div class="rg-admin-site-text__decision">
                    <x-admin.ui.textarea label="Accept as" id="rg-admin-suggestion-edit-{{ $row['id'] }}" rows="2" :value="$edited" :limit="\App\Support\Translations\SiteTextProposal::LIMIT" wire:model="edited" x-init="$nextTick(() => $el.focus())" :error="$errors->first('edited') ?: null" />
                    <div class="rg-admin-site-text__decision-actions">
                        <x-admin.ui.button size="sm" variant="ghost" wire:click="cancel">Cancel</x-admin.ui.button>
                        <x-admin.ui.button size="sm" variant="primary" wire:click="acceptEdited">Accept as edited</x-admin.ui.button>
                    </div>
                </div>
            @elseif ($this->rejecting === $row['id'])
                <div class="rg-admin-site-text__decision">
                    <x-admin.ui.textarea label="Why not (the translator reads this)" id="rg-admin-suggestion-reason-{{ $row['id'] }}" rows="2" :value="$reason" :limit="\App\Actions\Translations\DecideSiteTextSuggestionAction::REASON_LIMIT" wire:model="reason" x-init="$nextTick(() => $el.focus())" :error="$errors->first('reason') ?: null" />
                    <div class="rg-admin-site-text__decision-actions">
                        <x-admin.ui.button size="sm" variant="ghost" wire:click="cancel">Cancel</x-admin.ui.button>
                        <x-admin.ui.button size="sm" variant="primary" wire:click="reject">Reject</x-admin.ui.button>
                    </div>
                </div>
            @else
                <div class="rg-admin-site-text__decision-actions">
                    <x-admin.ui.button size="sm" wire:click="startReject({{ $row['id'] }})">Reject<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></x-admin.ui.button>
                    <x-admin.ui.button size="sm" wire:click="startEdit({{ $row['id'] }})">Edit<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></x-admin.ui.button>
                    <x-admin.ui.button size="sm" variant="primary" wire:click="accept({{ $row['id'] }})">Accept<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></x-admin.ui.button>
                </div>
            @endif
        @elseif ($tab === 'accepted' && $status === \App\Enums\SiteTextSuggestionStatus::Live)
            {{-- A batch shown whole: what of it is on the site, with its Revert in History. --}}
            <span class="rg-admin-table__meta">Accepted by {{ $row['decider'] ?? 'an administrator' }} · {{ $row['decidedWhen'] }}</span>
            <x-admin.ui.badge tone="success">On the site</x-admin.ui.badge>
        @elseif ($tab === 'accepted')
            <span class="rg-admin-table__meta">Accepted by {{ $row['decider'] ?? 'an administrator' }} · {{ $row['decidedWhen'] }}</span>
            @if ($row['release'] === 'live')
                <x-admin.ui.badge tone="success">On the site</x-admin.ui.badge>
            @elseif ($row['release'] === 'english')
                <x-admin.ui.inline-notice tone="warning">The release reads it, but its English changed since it was accepted, so it is not counted as on the site. Undo accept to look at it again against the English now.</x-admin.ui.inline-notice>
            @elseif ($row['release'] === 'changed')
                <x-admin.ui.inline-notice tone="warning">A release made this line something else since: {{ $row['lineGone'] ? 'the release has no such line any more' : ($row['reads'] === null ? 'the language lacks it now' : 'it reads “'.str_replace('|', ' | ', $row['reads']).'”') }}. A batch applies a change only to the text it was accepted on, so this one will not be applied: take it back, and suggest it again if it is still wanted.</x-admin.ui.inline-notice>
            @else
                <x-admin.ui.badge tone="outline">Waiting for a release</x-admin.ui.badge>
            @endif
            @if ($row['release'] === 'live')
                <span class="rg-admin-table__meta">Shown as on the site within the hour; revert it from History then.</span>
            @elseif ($row['batch'] !== null)
                {{-- Handed over, perhaps: taken out of the batch before anything else. --}}
                <x-admin.ui.badge tone="info">In batch #{{ $row['batch'] }}</x-admin.ui.badge>
                <x-admin.ui.button size="sm" wire:click="takeOut({{ $row['id'] }})">Take out of the batch<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></x-admin.ui.button>
            @else
                <x-admin.ui.button size="sm" wire:click="reopen({{ $row['id'] }})">Undo accept<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></x-admin.ui.button>
            @endif
        @else
            <x-admin.ui.badge :tone="match ($status) { \App\Enums\SiteTextSuggestionStatus::Rejected => 'danger', \App\Enums\SiteTextSuggestionStatus::Live => 'success', default => 'neutral' }">{{ $status->label() }}</x-admin.ui.badge>
            @if ($row['revertable'])
                <x-admin.ui.button size="sm" icon="rotate-ccw" wire:click="revert({{ $row['id'] }})">Revert<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></x-admin.ui.button>
            @endif
            @if ($row['reason'] !== null)
                <span class="rg-admin-table__meta">{{ $row['reason'] }}</span>
            @endif
            @if ($row['decider'] !== null)
                <span class="rg-admin-table__meta">{{ $row['decider'] }} · {{ $row['decidedWhen'] }}</span>
            @endif
        @endif
    </div>
</div>
