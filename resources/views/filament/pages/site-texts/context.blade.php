@php
    /*
     * The context of one site text, read for this line alone when the drawer
     * opens (SiteTextsPage::context()): where the code names it, its English
     * and its text in the target language form by form, what every language
     * has to keep, and what each other language says — all read only. The
     * other languages are many, so they come with their own search.
     */
    $subtitle = new \Illuminate\Support\HtmlString('<span x-text="context.key"></span>');
@endphp

<template x-if="context">
    <x-admin.ui.drawer id="rg-admin-site-texts-context" title="Context" :subtitle="$subtitle" x-on:dismiss="closeContext()">
        <section class="rg-admin-translation-context__section" aria-labelledby="rg-admin-site-texts-context-usage">
            <div class="rg-admin-section-label">
                <h3 id="rg-admin-site-texts-context-usage" class="rg-admin-section-label__text">Where it appears</h3>
            </div>
            <p class="rg-admin-translation-context__usage" x-show="context.areaText" x-text="context.areaText"></p>
            <ul class="rg-admin-site-text__usages" x-show="context.usages.length > 0" aria-label="Files that name this text">
                <template x-for="file in context.usages" x-bind:key="file">
                    <li x-text="file"></li>
                </template>
            </ul>
            <p class="rg-admin-translation-context__explainer" x-show="context.usages.length === 0" x-text="context.usageNote"></p>
        </section>

        <section class="rg-admin-translation-context__section" aria-labelledby="rg-admin-site-texts-context-item">
            <div class="rg-admin-section-label">
                <h3 id="rg-admin-site-texts-context-item" class="rg-admin-section-label__text">Text</h3>
            </div>
            <dl class="rg-admin-detail-list">
                <div class="rg-admin-detail-row">
                    <dt class="rg-admin-detail-row__label">Area</dt>
                    <dd class="rg-admin-detail-row__value" x-text="context.area"></dd>
                </div>
                <div class="rg-admin-detail-row">
                    <dt class="rg-admin-detail-row__label">Key</dt>
                    <dd class="rg-admin-detail-row__value rg-admin-detail-row__value--mono" x-text="context.key" x-bind:title="context.key"></dd>
                </div>
                <div class="rg-admin-detail-row">
                    <dt class="rg-admin-detail-row__label">Target language</dt>
                    <dd class="rg-admin-detail-row__value" x-text="context.target"></dd>
                </div>
            </dl>
        </section>

        <section class="rg-admin-translation-context__section" aria-labelledby="rg-admin-site-texts-context-english">
            <div class="rg-admin-section-label">
                <h3 id="rg-admin-site-texts-context-english" class="rg-admin-section-label__text">English reference</h3>
            </div>
            <template x-if="! context.plural">
                <div class="rg-admin-translation-row__source" lang="en" x-html="context.english[0].html"></div>
            </template>
            <template x-if="context.plural">
                <dl class="rg-admin-translation-row__source rg-admin-site-text__forms">
                    <template x-for="(form, index) in context.english" x-bind:key="index">
                        <div class="rg-admin-site-text__form">
                            <dt x-text="form.name"></dt>
                            <dd lang="en" x-html="form.html"></dd>
                        </div>
                    </template>
                </dl>
            </template>
        </section>

        <section class="rg-admin-translation-context__section" aria-labelledby="rg-admin-site-texts-context-translation">
            <div class="rg-admin-section-label">
                <h3 id="rg-admin-site-texts-context-translation" class="rg-admin-section-label__text">In the target language</h3>
                <span class="rg-admin-section-label__trailing" x-show="context.sameAsEnglish">Same as English</span>
            </div>
            <p class="rg-admin-translation-context__explainer" x-show="context.missing">Missing: this language has no such line, so its visitors read the English text.</p>
            <template x-if="context.translation.length === 1 && context.translation[0].name === null">
                <div class="rg-admin-translation-row__source" x-bind:lang="context.targetCode" x-bind:dir="context.dir" x-html="context.translation[0].html"></div>
            </template>
            <template x-if="context.translation.length > 1 || context.translation[0]?.name">
                <dl class="rg-admin-translation-row__source rg-admin-site-text__forms">
                    <template x-for="(form, index) in context.translation" x-bind:key="index">
                        <div class="rg-admin-site-text__form">
                            <dt x-text="form.name"></dt>
                            <dd x-bind:lang="context.targetCode" x-bind:dir="context.dir" x-html="form.html"></dd>
                        </div>
                    </template>
                </dl>
            </template>
        </section>

        <template x-if="context.mail">
            <section class="rg-admin-translation-context__section" aria-labelledby="rg-admin-site-texts-context-mail">
                <div class="rg-admin-section-label">
                    <h3 id="rg-admin-site-texts-context-mail" class="rg-admin-section-label__text">The email</h3>
                </div>
                <template x-if="! mail">
                    <x-admin.ui.button size="sm" icon="mail" class="rg-admin-site-text__mail-load" x-bind:disabled="mailLoading" x-on:click="loadMail()">Preview the email</x-admin.ui.button>
                </template>
                <template x-if="mail">
                    <div class="rg-admin-site-text__mail">
                        <p class="rg-admin-site-text__mail-subject" tabindex="-1" id="rg-admin-site-texts-mail-subject"><span class="rg-admin-site-text__mail-label">Subject</span> <bdi x-bind:lang="context.targetCode" x-bind:dir="context.dir"><span x-text="mail.subject[0]"></span><mark class="rg-admin-site-text__mail-mark" x-show="mail.subject[1] !== ''" x-text="mail.subject[1]"></mark><span x-text="mail.subject[2]"></span></bdi></p>
                        <p class="rg-admin-translation-context__explainer" x-show="mail.unmarked === 'unused'">This line is in no email shown here: it is kept for an error notice, or nothing reads it any more.</p>
                        <p class="rg-admin-translation-context__explainer" x-show="mail.unmarked === 'missing'">This language lacks the line, so its readers get it in English; nothing is marked.</p>
                        {{-- The email as its reader gets it, isolated from the panel: no scripts, and its links lead nowhere. --}}
                        <iframe class="rg-admin-site-text__mail-frame" sandbox="" title="The email in the target language" x-bind:srcdoc="mail.html"></iframe>
                        <p class="rg-admin-translation-context__explainer">Drawn by the code that sends it, for a sample reader<span x-show="mail.marked">. The marked text is this line</span>.</p>
                    </div>
                </template>
            </section>
        </template>

        <section class="rg-admin-translation-context__section" aria-labelledby="rg-admin-site-texts-context-note">
            <div class="rg-admin-section-label">
                <h3 id="rg-admin-site-texts-context-note" class="rg-admin-section-label__text">Note for translators</h3>
            </div>
            <template x-if="! context.canEditNote">
                <p class="rg-admin-translation-context__usage" x-text="context.note ? context.note.text : 'No note on this line.'"></p>
            </template>
            <template x-if="context.canEditNote">
                <div class="rg-admin-site-text__decision">
                    <label class="rg-admin-sr-only" for="rg-admin-site-texts-note">Note for translators</label>
                    <textarea id="rg-admin-site-texts-note" class="rg-admin-textarea rg-admin-textarea--compact" rows="3" maxlength="{{ \App\Actions\Translations\SaveSiteTextNoteAction::LIMIT }}" x-model="noteDraft" placeholder="What every translator should know about this line, in every language"></textarea>
                    <div class="rg-admin-site-text__decision-actions">
                        <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm" x-bind:disabled="savingNote || noteDraft.trim() === (context.note?.text ?? '')" x-on:click="saveNote()">Save note</button>
                    </div>
                </div>
            </template>
            <p class="rg-admin-translation-context__explainer" x-show="context.note" x-text="context.note ? 'Written by ' + (context.note.by ?? 'an administrator') + ' · ' + context.note.when + '. It stays here: it is never part of the site’s texts.' : ''"></p>
        </section>

        <section class="rg-admin-translation-context__section" aria-labelledby="rg-admin-site-texts-context-review">
            <div class="rg-admin-section-label">
                <h3 id="rg-admin-site-texts-context-review" class="rg-admin-section-label__text">Review</h3>
            </div>
            <p class="rg-admin-translation-context__usage" x-text="context.review.note"></p>
        </section>

        <section class="rg-admin-translation-context__section" aria-labelledby="rg-admin-site-texts-context-constraints">
            <div class="rg-admin-section-label">
                <h3 id="rg-admin-site-texts-context-constraints" class="rg-admin-section-label__text">Constraints</h3>
            </div>
            <dl class="rg-admin-detail-list">
                <div class="rg-admin-detail-row">
                    <x-admin.ui.icon name="braces" class="rg-admin-detail-row__icon" />
                    <dt class="rg-admin-detail-row__label">Placeholders to keep</dt>
                    <dd class="rg-admin-detail-row__value rg-admin-detail-row__value--mono" x-text="context.placeholders.length ? context.placeholders.join(', ') : 'None'"></dd>
                </div>
                <div class="rg-admin-detail-row" x-show="context.formCounts">
                    <x-admin.ui.icon name="list" class="rg-admin-detail-row__icon" />
                    <dt class="rg-admin-detail-row__label">Forms</dt>
                    <dd class="rg-admin-detail-row__value" x-text="context.formCounts"></dd>
                </div>
            </dl>
        </section>

        <section class="rg-admin-translation-context__section" aria-labelledby="rg-admin-site-texts-context-others">
            <div class="rg-admin-section-label">
                <h3 id="rg-admin-site-texts-context-others" class="rg-admin-section-label__text">Other languages</h3>
                <span class="rg-admin-section-label__trailing" x-text="context.others.length"></span>
            </div>
            <x-admin.ui.search-field
                class="rg-admin-site-text__others-search"
                placeholder="Search languages or their text"
                id="rg-admin-site-texts-others-search"
                clearable
                x-model="others"
            />
            <ul class="rg-admin-translation-context__others rg-admin-site-text__others" x-show="otherLanguages.length > 0">
                <template x-for="other in otherLanguages" x-bind:key="other.code">
                    <li class="rg-admin-translation-context__other">
                        <span class="rg-admin-translation-context__flag" aria-hidden="true" x-text="other.flag"></span>
                        <span class="rg-admin-translation-context__other-text">
                            <span class="rg-admin-translation-context__other-language" x-text="other.label"></span>
                            <span class="rg-admin-translation-context__other-translation" x-bind:lang="other.code" x-bind:dir="other.dir" x-html="other.html"></span>
                        </span>
                    </li>
                </template>
            </ul>
            <p class="rg-admin-translation-context__none" x-show="otherLanguages.length === 0">No language matches.</p>
        </section>

        <x-slot:footer>
            <span class="rg-admin-translation-context__note">Site texts come with a release: they change with the next one.</span>
        </x-slot:footer>
    </x-admin.ui.drawer>
</template>
