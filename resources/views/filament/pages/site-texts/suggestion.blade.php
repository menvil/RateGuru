{{--
    A line's suggestions, in its row: the viewer's own latest one of each
    kind — for the language's text, for the English — waiting, with Withdraw,
    or what became of it; and, while one is being written, the form for it:
    the line's text form by form, written the language's way (or the
    English's), and why — or the AI's draft of it, marked as one, to read,
    change, ask for again or discard. Drawn by the browser from its state, so
    a suggestion sent or withdrawn shows at once; the server never re-renders.
--}}
<template x-for="mine in (editing?.key === {{ $key }} ? [] : texts[{{ $key }}].mine)" x-bind:key="mine.id">
    <div class="rg-admin-site-text__mine">
        <span class="rg-admin-site-text__mine-label" x-text="mine.note"></span>
        <span class="rg-admin-site-text__mine-text" x-bind:lang="mine.kind === 'translation' ? locale : 'en'" x-bind:dir="mine.kind === 'translation' ? direction : 'ltr'" x-text="mine.proposed"></span>
        <template x-if="mine.answer">
            <span class="rg-admin-site-text__mine-text" lang="en" dir="ltr" x-text="'Answer: ' + mine.answer"></span>
        </template>
        <template x-if="mine.open">
            <div class="rg-admin-site-text__decision-actions">
                <button type="button" class="rg-admin-button rg-admin-button--ghost rg-admin-button--sm" x-bind:disabled="withdrawing" x-on:click="withdraw({{ $key }}, mine.id)">Withdraw<span class="rg-admin-sr-only" x-text="({ english: ': the English suggestion for ', question: ': the question about ' }[mine.kind] ?? ': ') + {{ $key }}"></span></button>
            </div>
        </template>
    </div>
</template>

<template x-if="editing?.key === {{ $key }}">
    <div class="rg-admin-site-text__editor" role="group" x-bind:aria-label="{ english: 'Suggest an English change', question: 'Ask about this line' }[editing.kind] ?? 'Suggest a change'">
        <span class="rg-admin-site-text__mine-label" x-show="editing.kind !== 'question'" x-text="editing.kind === 'english' ? 'Your English' : 'Your ' + label"></span>
        <template x-for="(form, index) in (editing.kind === 'question' ? [] : editing.forms)" x-bind:key="index">
            <label class="rg-admin-site-text__decision">
                {{-- A single form is still named, for assistive technology: the field has no other name. --}}
                <span x-bind:class="editing.forms.length > 1 ? 'rg-admin-site-text__mine-label' : 'rg-admin-sr-only'" x-text="editing.forms.length > 1 ? editing.names[index] : (editing.kind === 'english' ? 'Your English' : 'Your ' + label)"></span>
                <textarea class="rg-admin-textarea rg-admin-textarea--compact" rows="2" maxlength="{{ \App\Support\Translations\SiteTextProposal::LIMIT }}" x-bind:class="editing.ai ? 'rg-admin-textarea--info' : ''" x-model="editing.forms[index]" x-bind:readonly="drafting === editing.key" x-bind:lang="editing.lang" x-bind:dir="editing.dir" x-bind:aria-invalid="editing.error ? 'true' : null" x-bind:aria-describedby="[editing.error ? '{{ $row['dom'] }}-suggestion-error' : null, editing.ai ? '{{ $row['dom'] }}-suggestion-ai' : null].filter(Boolean).join(' ') || null"></textarea>
            </label>
        </template>
        <label class="rg-admin-site-text__decision">
            <span class="rg-admin-site-text__mine-label" x-text="editing.kind === 'question' ? 'Your question (an administrator answers it)' : 'Why (the administrator reads this)'"></span>
            <textarea class="rg-admin-textarea rg-admin-textarea--compact" rows="2" x-bind:maxlength="editing.kind === 'question' ? {{ \App\Actions\Translations\AskAboutSiteTextAction::LIMIT }} : {{ \App\Actions\Translations\SuggestSiteTextChangeAction::WHY_LIMIT }}" x-model="editing.why" x-bind:aria-invalid="editing.kind === 'question' && editing.error ? 'true' : null" x-bind:aria-describedby="editing.kind === 'question' && editing.error ? '{{ $row['dom'] }}-suggestion-error' : null"></textarea>
        </label>
        <p class="rg-admin-site-text__ai-note" id="{{ $row['dom'] }}-suggestion-ai" x-show="editing.ai" x-text="aiNote()"></p>
        <p class="rg-admin-translation-context__explainer" x-show="editing.kind === 'english'">An English change reaches every language: each is translated again and checked again once it comes with a release.</p>
        <p class="rg-admin-error" id="{{ $row['dom'] }}-suggestion-error" role="alert" x-show="editing.error" x-text="editing.error"></p>
        <div class="rg-admin-site-text__decision-actions">
            <button type="button" class="rg-admin-button rg-admin-button--ghost rg-admin-button--sm" x-bind:disabled="editing.saving" x-on:click="cancelSuggest()" x-text="editing.ai ? 'Discard' : 'Cancel'">Cancel</button>
            <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm" x-show="editing.ai" x-bind:aria-disabled="drafting !== null || editing.saving ? 'true' : null" x-bind:aria-busy="drafting === editing.key ? 'true' : null" x-on:click="draftWithAi(editing.key)" x-text="drafting === editing.key ? 'Asking AI…' : 'Regenerate'">Regenerate</button>
            <button type="button" class="rg-admin-button rg-admin-button--primary rg-admin-button--sm" x-bind:disabled="editing.saving" x-on:click="sendSuggestion()" x-text="editing.kind === 'question' ? 'Send question' : 'Send suggestion'">Send suggestion</button>
        </div>
    </div>
</template>
