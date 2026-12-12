@php
    /*
     * Glossary (TranslationGlossaryPage): the header band with its figures; the
     * term being added or changed; the terms, filtered by language, each with
     * its language, the form a translation must give it and a note.
     */
    use App\Support\Translations\TranslationGlossary;

    $columns = '--rg-admin-table-columns: minmax(140px, 1fr) minmax(150px, 1fr) minmax(140px, 1fr) minmax(160px, 1.4fr) 88px; --rg-admin-table-min-width: 760px';
    $changing = $draft['id'] !== null;
@endphp

<div class="rg-admin rg-admin-screen">
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-translation-glossary-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-translation-glossary-title" class="rg-admin-page-header__title">Glossary</h1>
            <p class="rg-admin-page-header__description">
                Terms a machine translation must give a set form: a name every language keeps as it is, or a word one language always says one way. Each goes with every AI translation whose English uses it.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Terms</dt>
                <dd class="rg-admin-stat__value">{{ number_format($total) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">For every language</dt>
                <dd class="rg-admin-stat__value">{{ number_format($everywhere) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Languages with their own</dt>
                <dd class="rg-admin-stat__value">{{ number_format($withTerms) }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        <x-admin.ui.card
            :title="$changing ? 'Change a term' : 'Add a term'"
            description="For every language, a term kept as it is takes itself as its form: RateGuru → RateGuru. A language's own term wins over one for every language."
        >
            <form class="rg-admin-glossary__form" wire:submit="saveTerm">
                <div class="rg-admin-field">
                    <div class="rg-admin-field__head"><label class="rg-admin-label" for="rg-admin-glossary-locale">Language</label></div>
                    <select id="rg-admin-glossary-locale" class="rg-admin-condition__select" wire:model="draft.locale">
                        @foreach ($languages as $code => $name)
                            <option value="{{ $code }}">{{ $name }}</option>
                        @endforeach
                    </select>
                    @error('draft.locale')<p class="rg-admin-error">{{ $message }}</p>@enderror
                </div>
                <x-admin.ui.text-field label="English term" id="rg-admin-glossary-term" :value="$draft['term']" :error="$errors->first('draft.term') ?: null" hint="As the English writes it; any case matches." wire:model="draft.term" />
                <x-admin.ui.text-field label="Required form" id="rg-admin-glossary-form" :value="$draft['form']" :error="$errors->first('draft.form') ?: null" hint="What a translation must say for it." wire:model="draft.form" />
                <x-admin.ui.text-field label="Note" id="rg-admin-glossary-note" :value="$draft['note']" :error="$errors->first('draft.note') ?: null" hint="Optional: why, for whoever reads the glossary." wire:model="draft.note" />
                <div class="rg-admin-glossary__actions">
                    @if ($changing)
                        <x-admin.ui.button variant="ghost" type="button" wire:click="cancel">Cancel</x-admin.ui.button>
                    @endif
                    <x-admin.ui.button variant="primary" type="submit">{{ $changing ? 'Save term' : 'Add term' }}</x-admin.ui.button>
                </div>
            </form>
        </x-admin.ui.card>

        <div class="rg-admin-table">
            <div class="rg-admin-card__header rg-admin-glossary__list-header">
                <div>
                    <h2 class="rg-admin-card__title">Terms</h2>
                    <p class="rg-admin-card__description">Open one to change it.</p>
                </div>
                <label class="rg-admin-sr-only" for="rg-admin-glossary-filter">Show terms for</label>
                <select id="rg-admin-glossary-filter" class="rg-admin-condition__select rg-admin-condition__select--auto" wire:model.live="language">
                    <option value="">Every term</option>
                    @foreach ($languages as $code => $name)
                        <option value="{{ $code }}">{{ $code === TranslationGlossary::EVERY_LANGUAGE ? 'For every language' : $name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="rg-admin-table__scroll">
                <div class="rg-admin-table__grid" role="table" aria-label="Glossary terms" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">English term</div>
                        <div class="rg-admin-table__cell" role="columnheader">Language</div>
                        <div class="rg-admin-table__cell" role="columnheader">Required form</div>
                        <div class="rg-admin-table__cell" role="columnheader">Note</div>
                        <div class="rg-admin-table__cell" role="columnheader"><span class="rg-admin-sr-only">Actions</span></div>
                    </div>
                    @forelse ($terms as $term)
                        <div class="rg-admin-table__row" role="row" wire:key="glossary-term-{{ $term->id }}">
                            <div class="rg-admin-table__cell" role="cell">
                                <button type="button" class="rg-admin-table__name rg-admin-table__name--link" lang="en" wire:click="edit({{ $term->id }})">{{ $term->term }}</button>
                            </div>
                            <div class="rg-admin-table__cell" role="cell">{{ $languages[$term->locale] ?? $term->locale }}</div>
                            <div class="rg-admin-table__cell" role="cell" @if ($term->locale !== TranslationGlossary::EVERY_LANGUAGE) lang="{{ $term->locale }}" @endif>{{ $term->form }}</div>
                            <div class="rg-admin-table__cell rg-admin-glossary__note" role="cell">{{ $term->note }}</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell">
                                <x-admin.ui.icon-button icon="pencil" :label="'Change '.$term->term" variant="ghost" size="sm" wire:click="edit({{ $term->id }})" />
                                <x-admin.ui.icon-button icon="x" :label="'Remove '.$term->term" variant="ghost" size="sm" wire:click="remove({{ $term->id }})" />
                            </div>
                        </div>
                    @empty
                        <div class="rg-admin-table__row" role="row">
                            <div class="rg-admin-table__cell" role="cell">{{ $total === 0 ? 'No term yet: machine translations choose every word themselves.' : 'No term for this language.' }}</div>
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
