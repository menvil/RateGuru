{{--
    The browser's half of Translation Center's site texts: every line of the
    target language as the server sent it — data, not rows — the filters, the
    page of rows drawn and the URL.

    Filtering never asks the server: the search, the area and Not reviewed /
    Changed / All run over every line, the search over a compact index of
    each line's key and text made once as the screen starts, and the rows of
    one page (perPage) are drawn from what they let through; the search, the
    filters and the page are kept in the URL with replaceState. Any change of
    the search or a filter goes back to the first page. A link with ?key=
    shows that line — on its page, the filters loosened if they would hide
    it. The form being written and the AI draft on its way are the screen's,
    not a row's: a row drawn again shows them as they were left, and a form
    left open on another page is said so, with a way back to it. Opening a
    line's context asks the server for that line alone, and Looks right sends
    one line's key, the language and the fingerprint of the text it showed,
    the row and the figures then updated from the answer; choosing another
    target language is the one thing that re-renders the page. Nothing here
    writes a text: they come with a release.

    Registered once, before Alpine starts; a re-render keeps the registration.
--}}
<script>
    (() => {
        const register = () => window.Alpine.data('rgAdminSiteTexts', (config) => ({
            locale: config.locale,
            label: config.label,
            direction: config.direction,
            // The suggestion being written: its line, kind, text form by form and why.
            editing: null,
            withdrawing: false,
            // The key whose AI draft is on its way: one at a time, every request may be a paid one;
            // and how many were asked for, so an answer to one the translator moved away from is dropped.
            drafting: null,
            draftAsked: 0,
            // What a screen reader is told, politely.
            announcement: '',
            // The drawer's note for translators as it is being written, and whether it is on its way.
            noteDraft: '',
            savingNote: false,
            texts: {},
            order: [],
            // The keys the search and the filters let through, in the catalogs' order: worked out again (refilter)
            // at the moment anything they depend on changes — never in an effect of its own, which Alpine may run
            // after the rows it changes have been drawn.
            matches: [],
            // The filters, each change of which goes back to the first page; read and written as query, area and mode.
            filters: { query: '', area: '', mode: 'all' },
            page: 1,
            perPage: config.perPage,
            // The key whose check is on its way, so its button waits.
            marking: null,
            linked: null,
            context: null,
            // Counts the openings of the drawer asked for, so only the latest one's answer is shown.
            contextAsked: 0,
            // The drawer's own search among the other languages.
            others: '',
            // The drawer's email, once asked for, and whether it is on its way.
            mail: null,
            mailLoading: false,
            switching: false,

            init() {
                const wire = this.$wire
                const dispatch = this.$dispatch

                this.server = () => wire
                this.notify = (name, detail) => dispatch(name, detail)

                // What the search looks in: the key, then the English, the language's text and the text it was
                // checked on, every form of each, as the row draws them.
                JSON.parse(this.$el.querySelector(':scope > script[data-site-texts]').textContent).forEach((text, index) => {
                    const forms = [...text.english, ...text.translation, ...(text.checked ?? [])]

                    this.texts[text.key] = { ...text, dom: `rg-admin-site-text-${index}`, search: [text.key, ...forms.map((form) => form.text)].join(' ').toLowerCase() }
                    this.order.push(text.key)
                })

                const params = new URLSearchParams(location.search)
                const area = params.get('area') ?? ''

                this.query = (params.get('q') ?? '').trim().slice(0, config.queryLimit)
                this.area = config.areas.includes(area) ? area : ''
                this.mode = config.modes.includes(params.get('mode') ?? '') ? params.get('mode') : 'all'
                // After the filters, which go back to the first page as they are set.
                this.page = Math.max(1, Number.parseInt(params.get('page') ?? '1', 10) || 1)

                this.refilter()

                this.$watch('query', () => this.remember())
                this.$watch('area', () => this.remember())
                this.$watch('mode', () => this.remember())
                this.$watch('current', () => this.remember())
                this.$nextTick(() => {
                    this.remember()
                    this.follow(params.get('key'))

                    // A new target language was chosen: focus goes back to where it was chosen.
                    if (window.rgAdminSiteTextsRefocus) {
                        delete window.rgAdminSiteTextsRefocus
                        document.getElementById('rg-admin-site-texts-target-trigger')?.focus()
                    }
                })
            },

            // Filters -------------------------------------------------------------

            get query() {
                return this.filters.query
            },
            set query(value) {
                this.filter('query', value)
            },
            get area() {
                return this.filters.area
            },
            set area(value) {
                this.filter('area', value)
            },
            get mode() {
                return this.filters.mode
            },
            set mode(value) {
                this.filter('mode', value)
            },
            // A search or a filter changed: the first page of what it shows. Set to what it already is — as a
            // control bound to it may, starting — it stays where it is.
            filter(name, value) {
                if (this.filters[name] !== value) {
                    this.filters[name] = value
                    this.page = 1
                    this.refilter()
                }
            },
            get needle() {
                return this.query.trim().toLowerCase()
            },
            shows(key) {
                const text = this.texts[key]

                // A line whose form is open stays in the list whatever the filters say — its check taken back in
                // another tab and read afresh, say — so what is typed in it is never hidden away. It follows them
                // again once the form closes.
                if (this.editing?.key === key) {
                    return true
                }

                if (this.area !== '' && text.area !== this.area) {
                    return false
                }

                if (this.mode !== 'all' && text.state !== this.mode) {
                    return false
                }

                return this.needle === '' || text.search.includes(this.needle)
            },
            // What the filters let through, worked out now: after a filter, the form open or a line's check
            // changed (setEditing, review), so every row, figure and page drawn from it reads the new list. A
            // page its lines have all left is the last page left, so the list growing again later moves no one.
            refilter() {
                this.matches = this.order.filter((key) => this.shows(key))
                this.page = Math.min(this.page, this.pages)
            },
            get shown() {
                return this.matches.length
            },
            get resultText() {
                return `${this.figure(this.shown)} of ${this.figure(this.order.length)} ${this.order.length === 1 ? 'text' : 'texts'}`
            },
            figure(number) {
                return Number(number).toLocaleString('en-US')
            },
            clearFilters() {
                this.query = ''
                this.area = ''
                this.mode = 'all'
                this.$nextTick(() => document.getElementById('rg-admin-site-texts-search')?.focus())
            },
            remember() {
                const url = new URL(location.href)
                const query = this.query.trim()

                query === '' ? url.searchParams.delete('q') : url.searchParams.set('q', query)
                this.area === '' ? url.searchParams.delete('area') : url.searchParams.set('area', this.area)
                this.mode === 'all' ? url.searchParams.delete('mode') : url.searchParams.set('mode', this.mode)
                this.current === 1 ? url.searchParams.delete('page') : url.searchParams.set('page', this.current)
                // A link to one text is followed once, not again on every reload or language.
                url.searchParams.delete('key')

                // Livewire keeps what it needs in history.state; it stays as it is.
                if (url.href !== location.href) {
                    history.replaceState(history.state, '', url)
                }
            },

            // Pages ---------------------------------------------------------------

            get pages() {
                return Math.max(1, Math.ceil(this.matches.length / this.perPage))
            },
            // The page asked for, within the pages there are now (refilter keeps it so; a page asked for from the
            // URL may be past them until it has run).
            get current() {
                return Math.min(this.page, this.pages)
            },
            get pageTexts() {
                const start = (this.current - 1) * this.perPage

                return this.matches.slice(start, start + this.perPage).map((key) => this.texts[key])
            },
            // What the footer is drawn from (x-admin.ui.pagination).
            get paging() {
                return { page: this.current, last: this.pages, total: this.matches.length, perPage: this.perPage }
            },
            // The page the filters put a line on, or null for one they hide.
            pageOf(key) {
                const index = this.matches.indexOf(key)

                return index < 0 ? null : Math.floor(index / this.perPage) + 1
            },
            onPage(key) {
                return this.pageOf(key) === this.current
            },
            // A page chosen in the footer: its rows from the top, focus left on what was pressed. The top is
            // below the sticky top bar, which the grid's scroll-margin-top keeps it clear of.
            goToPage(page) {
                this.page = Math.min(Math.max(1, Number(page) || 1), this.pages)
                this.$nextTick(() => {
                    const grid = this.$refs.grid

                    grid && grid.getBoundingClientRect().top < (Number.parseFloat(getComputedStyle(grid).scrollMarginTop) || 0) && grid.scrollIntoView({ block: 'start' })
                })
            },
            // Where the list is — its page, search and filters — so an answer that comes after the translator
            // took it somewhere else moves neither the list nor focus.
            listView() {
                return JSON.stringify([this.current, this.filters.query, this.filters.area, this.filters.mode])
            },
            // The page a line is on, shown, for focus to go on to it there.
            reveal(key) {
                const page = this.pageOf(key)

                if (page !== null) {
                    this.page = page
                }
            },
            // The page of the line whose form is open, while another page is on screen.
            get openElsewhere() {
                return this.editing === null || this.onPage(this.editing.key) ? null : this.pageOf(this.editing.key)
            },
            get openElsewhereText() {
                const editing = this.editing
                const what = { english: 'An English suggestion', question: 'A question' }[editing?.kind] ?? 'A suggestion'

                return editing ? `${what} for ${editing.key} is still being written, on page ${this.figure(this.openElsewhere ?? 1)}. What is in it is kept.` : ''
            },
            showOpenForm() {
                const key = this.editing?.key

                if (! key) {
                    return
                }

                this.reveal(key)
                this.$nextTick(() => {
                    const field = document.getElementById(this.texts[key].dom)?.querySelector('.rg-admin-site-text__editor textarea')

                    field?.scrollIntoView({ block: 'center' })
                    field?.focus({ preventScroll: true })
                })
            },

            // A link to one text: shown on its page, scrolled to, and its Context button focused.
            follow(key) {
                // Its own keys only: "constructor" is on every object.
                if (! key || ! Object.hasOwn(this.texts, key)) {
                    return
                }

                if (! this.shows(key)) {
                    this.query = ''
                    this.area = ''
                    this.mode = 'all'
                }

                this.reveal(key)
                this.linked = key
                this.focusWhenShown(key)
                setTimeout(() => this.linked === key && (this.linked = null), 4000)
            },
            // The page is still starting: the row appears once Alpine has drawn the page it is on, which is not
            // before this runs, so focus waits for the row to be drawn.
            focusWhenShown(key, frames = 30) {
                const button = document.getElementById(this.texts[key].dom)?.querySelector('.rg-admin-translation-row__context')

                if (button && button.getClientRects().length > 0) {
                    button.closest('[role="row"]').scrollIntoView({ block: 'center' })
                    button.focus({ preventScroll: true })

                    return
                }

                if (frames > 0) {
                    requestAnimationFrame(() => this.focusWhenShown(key, frames - 1))
                }
            },

            // The form being written, opened or closed: a line whose form is open stays in the list.
            setEditing(editing) {
                this.editing = editing
                this.refilter()
            },
            // A line's check as the server now says it, which may take it out of Not reviewed or Reviewed.
            review(key, review) {
                Object.assign(this.texts[key], review)
                this.refilter()
            },
            // Once the rows have been drawn again — Alpine's next tick, then the frame in which x-show shows
            // again what it hid — so what focus goes to is there to take it.
            afterDrawn(callback) {
                const frame = document.visibilityState === 'visible' ? requestAnimationFrame : setTimeout

                this.$nextTick(() => frame(() => callback()))
            },
            // An answer that comes after the translator took the list elsewhere leaves focus where they put it,
            // unless the list it changed took that away — a page button for a page there no longer is: then the
            // page left on screen takes it from the footer, or the search when there is no footer. Focus they
            // moved on themselves before the rows were drawn again stays where they moved it.
            keepFocus(had) {
                this.afterDrawn(() => {
                    const now = document.activeElement

                    if (! had || had === document.body || (now && now !== document.body && now !== had) || (had.isConnected && had.getClientRects().length > 0 && ! had.disabled)) {
                        return
                    }

                    const page = this.$refs.footer?.querySelector('.rg-admin-pagination__page[aria-current="page"]')

                    ;(page?.getClientRects().length ? page : document.getElementById('rg-admin-site-texts-search'))?.focus()
                })
            },

            // Drawing a row -------------------------------------------------------

            areaLabel(area) {
                return config.areaLabels[area] ?? area
            },
            // A line's forms are one unnamed box, or named forms one under another.
            single(forms) {
                return forms.length === 1 && ! forms[0].name
            },
            named(forms) {
                return forms.length > 1 || (forms.length === 1 && !! forms[0].name)
            },
            // A form as HTML: escaped first, so nothing in it is ever read as markup, then each :placeholder —
            // letters, digits and underscores only, which escaping leaves as they are — isolated left to right,
            // as SiteTextsPage::marked() does on the server.
            marked(text) {
                return String(text)
                    .replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[character])
                    .replace(/:[a-zA-Z_][a-zA-Z0-9_]*/g, '<bdi dir="ltr" class="rg-admin-site-text__placeholder">$&</bdi>')
            },

            // Review --------------------------------------------------------------

            state(key) {
                return this.texts[key].state
            },
            note(key) {
                return this.texts[key].note
            },
            // The tone and words of a row's one badge.
            badge(key) {
                return { reviewed: ['success', 'Reviewed'], unreviewed: ['outline', 'Not reviewed'], changed: ['warning', 'Changed since review'] }[this.texts[key].state] ?? ['outline', '']
            },
            count(state) {
                return this.order.filter((key) => this.texts[key].state === state).length
            },
            // Never while the row's own form is open or its AI draft is on its way, nor a form opened while the
            // check is: under Not reviewed the row leaves the list once checked, and the form would go with it.
            async markReviewed(key) {
                if (this.marking !== null || this.editing?.key === key || this.drafting === key) {
                    return
                }

                const text = this.texts[key]
                const view = this.listView()

                this.marking = key

                try {
                    const result = await this.server().markReviewed(key, this.locale, text.fingerprint)

                    if (! result?.reviewed) {
                        this.toast(result?.error ?? 'The check was not recorded. Try again.', 'error')

                        return
                    }

                    // Focus goes on to the next line still to check, as the button it was on goes —
                    // and under Not reviewed or Changed the whole row with it.
                    // Never the line whose form is open: its Looks right waits for the form.
                    const next = this.order.slice(this.order.indexOf(key) + 1).find((other) => this.shows(other) && this.texts[other].state !== 'reviewed' && this.editing?.key !== other)
                    const moved = this.listView() !== view
                    const had = document.activeElement

                    this.review(key, result.review)

                    if (this.context?.key === key) {
                        this.context.review = result.review
                    }

                    // Another page, search or filter chosen while the check was on its way: they stay, focus too.
                    if (moved) {
                        this.keepFocus(had)

                        return
                    }

                    // On the page it is on now, the rows having moved up; the next page when it is there.
                    next && this.reveal(next)
                    this.afterDrawn(() => {
                        const button = next ? document.getElementById(this.texts[next].dom)?.querySelector('.rg-admin-site-text__looks-right') : null

                        ;(button ?? document.getElementById('rg-admin-site-texts-search'))?.focus()
                    })
                } catch {
                    this.toast('The check was not recorded: the server did not answer. Try again.', 'error')
                } finally {
                    this.marking = null
                }
            },

            // Review again: the line's check taken back, so it is Not reviewed once more. Focus stays on its
            // row — on Looks right, now shown again — unless the row leaves the list under Reviewed: then it
            // goes on to the next line there, as Looks right goes on under Not reviewed.
            async reviewAgain(key) {
                if (this.marking !== null || this.editing?.key === key || this.drafting === key) {
                    return
                }

                const text = this.texts[key]
                const view = this.listView()

                this.marking = key

                try {
                    const result = await this.server().reviewAgain(key, this.locale, text.fingerprint, text.stamp)

                    if (! result?.reopened) {
                        this.toast(result?.error ?? 'The check was not taken back. Try again.', 'error')

                        return
                    }

                    const next = this.order.slice(this.order.indexOf(key) + 1).find((other) => this.shows(other) && this.texts[other].state === 'reviewed' && this.editing?.key !== other)
                    const moved = this.listView() !== view
                    const had = document.activeElement

                    this.review(key, result.review)

                    if (this.context?.key === key) {
                        this.context.review = result.review
                    }

                    this.toast('Sent back to be checked again: it is Not reviewed now.')

                    // Another page, search or filter chosen while it was on its way: they stay, focus too.
                    if (moved) {
                        this.keepFocus(had)

                        return
                    }

                    this.reveal(this.shows(key) ? key : next)
                    this.afterDrawn(() => {
                        const button = this.shows(key)
                            ? document.getElementById(text.dom)?.querySelector('.rg-admin-site-text__looks-right')
                            : (next ? document.getElementById(this.texts[next].dom)?.querySelector('.rg-admin-site-text__review-again') : null)

                        ;(button ?? document.getElementById('rg-admin-site-texts-search'))?.focus()
                    })
                } catch {
                    this.toast('The check was not taken back: the server did not answer. Try again.', 'error')
                } finally {
                    this.marking = null
                }
            },

            // Suggestions ---------------------------------------------------------

            // Opens the form on a line's text as its row draws it — the language's, or the English —
            // form by form, each named; a line the language lacks starts empty, with its forms. One
            // form at a time: what is typed in one is never thrown away by opening another. Not while
            // the line's check is being recorded or taken back, which may take the row out of the list.
            startSuggest(key, kind) {
                if (this.editing !== null || this.drafting !== null || this.marking === key) {
                    return
                }

                const english = kind === 'english'
                const forms = this.texts[key][english ? 'english' : 'translation']

                this.setEditing({
                    key,
                    kind,
                    forms: forms.length ? forms.map((form) => form.text) : (this.texts[key].plural ? config.formNames.map(() => '') : ['']),
                    names: this.named(forms) ? forms.map((form) => form.name) : config.formNames,
                    why: '',
                    error: null,
                    saving: false,
                    lang: english ? 'en' : this.locale,
                    dir: english ? 'ltr' : this.direction,
                    // Where focus goes back to once the form closes.
                    from: document.activeElement,
                    // Who drafted it, when the AI did.
                    ai: null,
                })

                this.$nextTick(() => document.getElementById(this.texts[key].dom)?.querySelector('.rg-admin-site-text__editor textarea')?.focus())
            },
            // AI translate (a line the language lacks), Suggest alternative (one it has) and Update with AI
            // (one whose English changed) ask the engine for a draft of the line, form by form, and put it in
            // the line's form, marked as the AI's; Regenerate asks again. Nothing is stored or sent until the
            // translator sends it. One draft at a time, every one may be a paid call: while it is on its way
            // the line's buttons wait (aria-disabled, so focus stays where it is) and its fields are read
            // only; an answer the translator moved away from — the form closed, or asked again — is dropped.
            async draftWithAi(key) {
                const into = this.editing

                if (this.drafting !== null || this.marking === key || into?.saving || (into !== null && (into.key !== key || into.kind !== 'translation'))) {
                    return
                }

                const asked = ++this.draftAsked

                this.drafting = key
                this.announce('Asking the AI for a draft…')

                try {
                    const result = await this.server().aiDraft(key, this.locale, this.texts[key].fingerprint)

                    if (asked !== this.draftAsked || this.editing !== into) {
                        return
                    }

                    if (! result?.drafted) {
                        this.toast(result?.error ?? 'No draft came back. Try again.', 'error')

                        return
                    }

                    // Filtered out meanwhile, or on a page other than the one shown: a form is never opened where
                    // nobody sees it, nor the page changed under the translator to show it.
                    if (into === null && ! this.onPage(key)) {
                        this.toast(this.shows(key)
                            ? 'That line is on another page now, so its draft was not opened. Ask again from its page.'
                            : 'The filters hide that line now, so its draft was not opened. Ask again once it shows.', 'error')

                        return
                    }

                    this.drafting = null

                    if (into === null) {
                        this.startSuggest(key, 'translation')

                        // Its form did not open: the draft has nowhere to go.
                        if (this.editing?.key !== key) {
                            return
                        }
                    } else {
                        this.$nextTick(() => document.getElementById(this.texts[key].dom)?.querySelector('.rg-admin-site-text__editor textarea')?.focus())
                    }

                    Object.assign(this.editing, { forms: [...result.forms], names: result.names, ai: { by: result.by, forms: [...result.forms] }, error: null })
                    this.announce('The AI draft is in the form. Read it before you send it.')
                } catch {
                    if (asked === this.draftAsked) {
                        this.toast('No draft came back: the server did not answer. Try again.', 'error')
                    }
                } finally {
                    if (asked === this.draftAsked) {
                        this.drafting = null
                    }
                }
            },
            // What the form says of an AI draft: whose, and whether it was changed since.
            aiNote() {
                const ai = this.editing?.ai

                if (! ai) {
                    return ''
                }

                const edited = this.editing.forms.some((form, index) => form !== ai.forms[index])

                return `${edited ? 'AI draft, edited' : 'AI draft'}${ai.by ? ` · ${ai.by}` : ''}. Read it and change what needs changing before you send it.`
            },
            announce(message) {
                this.announcement = ''
                this.$nextTick(() => this.announcement = message)
            },
            cancelSuggest() {
                this.closeSuggest(this.editing)
            },
            // The form closes and focus goes back to what opened it — or, gone, to the row's Suggest change; the
            // row itself gone, the filters hiding it once its form closed, to the search field.
            closeSuggest(editing) {
                // A draft still on its way is nobody's now.
                this.draftAsked++
                this.drafting = null
                this.setEditing(null)
                this.afterDrawn(() => {
                    const shown = (element) => element?.isConnected && element.getClientRects().length > 0 ? element : null

                    ;(shown(editing?.from) ?? shown(this.suggestButton(editing?.key)) ?? document.getElementById('rg-admin-site-texts-search'))?.focus()
                })
            },
            suggestButton(key) {
                const row = key ? document.getElementById(this.texts[key].dom) : null

                return row?.querySelector('.rg-admin-site-text__suggest') ?? null
            },
            async sendSuggestion() {
                const editing = this.editing

                if (! editing || editing.saving) {
                    return
                }

                editing.saving = true

                try {
                    // An AI draft goes as its forms joined, in the language's own order, so no condition of the
                    // line as it is now is put back on them by position.
                    const text = editing.ai ? editing.forms.join('|') : editing.forms
                    const asked = editing.kind === 'question'
                    const answer = asked
                        ? await this.server().askQuestion(editing.key, this.locale, editing.why, this.texts[editing.key].fingerprint)
                        : await this.server().suggestChange(editing.key, this.locale, editing.kind, text, editing.why, this.texts[editing.key].fingerprint, editing.ai !== null)
                    const result = asked ? { ...answer, suggested: answer?.asked } : answer

                    if (! result?.suggested) {
                        result?.field ? editing.error = result.error : this.toast(result?.error ?? `The ${editing.kind === 'question' ? 'question' : 'suggestion'} was not sent. Try again.`, 'error')

                        return
                    }

                    // It replaces the viewer's earlier one of its kind, as the server did.
                    this.texts[editing.key].mine = [...this.texts[editing.key].mine.filter((mine) => mine.kind !== result.mine.kind), result.mine]
                        .sort((a, b) => (a.kind === 'english') - (b.kind === 'english'))
                    // A form opened meanwhile, after this one was cancelled, is the translator's: it stays.
                    if (this.editing === editing) {
                        this.closeSuggest(editing)
                    }

                    this.toast(asked ? 'Asked. The answer shows here once an administrator gives it.' : 'Sent. An administrator decides; nothing changes on the site until a release.')
                } catch {
                    this.toast(`The ${editing.kind === 'question' ? 'question' : 'suggestion'} was not sent: the server did not answer. Try again.`, 'error')
                } finally {
                    editing.saving = false
                }
            },
            async withdraw(key, id) {
                if (this.withdrawing) {
                    return
                }

                this.withdrawing = true

                try {
                    const result = await this.server().withdrawSuggestion(id, this.locale)

                    if (! result?.withdrawn) {
                        this.toast(result?.error ?? 'It was not withdrawn. Try again.', 'error')

                        return
                    }

                    // What of the viewer's the row shows now — an earlier one, decided, again — as the server says.
                    // Its Withdraw goes with it: focus goes on to the row's Suggest change.
                    this.texts[key].mine = result.mine ?? this.texts[key].mine.filter((mine) => mine.id !== id)
                    this.$nextTick(() => this.suggestButton(key)?.focus())
                } catch {
                    this.toast('It was not withdrawn: the server did not answer. Try again.', 'error')
                } finally {
                    this.withdrawing = false
                }
            },

            // Context -------------------------------------------------------------

            // Only the latest opening is shown: an answer to one asked before another, or before the
            // drawer was closed, is dropped instead of opening the drawer again.
            async openContext(key) {
                const asked = ++this.contextAsked
                const context = await this.server().context(key, this.locale).catch(() => null)

                if (asked !== this.contextAsked) {
                    return
                }

                if (! context) {
                    this.toast('This text is not in the release any more. Reload the page to see the current texts.', 'error')

                    return
                }

                this.others = ''
                this.mail = null

                // The drawer reads the check afresh: one made meanwhile, in another tab, shows in the row too —
                // as long as the row shows the text it was made on; a release since, and the row is to be reloaded.
                if (context.fingerprint === this.texts[key].fingerprint) {
                    this.review(key, context.review)
                } else {
                    this.toast('A release changed this text since the page was opened. Reload the page to check it as it is now.', 'error')
                }

                this.noteDraft = context.note?.text ?? ''
                this.context = context
            },
            async saveNote() {
                const context = this.context

                if (! context || this.savingNote) {
                    return
                }

                this.savingNote = true

                try {
                    // The note as the drawer opened on it, so one changed meanwhile by someone else is not overwritten.
                    const sent = this.noteDraft
                    const result = await this.server().saveNote(context.key, sent, context.note?.text ?? '')

                    if (! result?.saved) {
                        this.toast(result?.error ?? 'The note was not saved. Try again.', 'error')

                        return
                    }

                    context.note = result.note

                    // Another line's drawer opened meanwhile, or more typed while it was sent, keeps what is in the field.
                    if (this.context === context && this.noteDraft === sent) {
                        this.noteDraft = result.note?.text ?? ''
                    }

                    this.texts[context.key].lineNote = result.note?.text ?? null
                    this.toast(result.note ? 'Note saved. Every translator of this line sees it.' : 'Note taken away.')
                } catch {
                    this.toast('The note was not saved: the server did not answer. Try again.', 'error')
                } finally {
                    this.savingNote = false
                }
            },
            closeContext() {
                this.contextAsked++
                // After the drawer has let go of focus and handed it back.
                this.$nextTick(() => {
                    this.context = null
                    this.mail = null
                })
            },
            async loadMail() {
                const key = this.context?.key

                if (! key || this.mailLoading) {
                    return
                }

                this.mailLoading = true

                try {
                    const mail = await this.server().mailPreview(key, this.locale)

                    // The drawer may have moved on to another line meanwhile.
                    if (this.context?.key === key) {
                        if (! mail) {
                            this.toast('This email could not be drawn. Reload the page and try again.', 'error')

                            return
                        }

                        this.mail = mail
                        // The button that had focus is gone: the preview it drew takes it.
                        this.$nextTick(() => document.getElementById('rg-admin-site-texts-mail-subject')?.focus())
                    }
                } catch {
                    this.toast('The email was not drawn: the server did not answer. Try again.', 'error')
                } finally {
                    this.mailLoading = false
                }
            },
            get otherLanguages() {
                const needle = this.others.trim().toLowerCase()

                if (! this.context) {
                    return []
                }

                return needle === '' ? this.context.others : this.context.others.filter((other) => other.search.includes(needle))
            },

            // Target language -----------------------------------------------------

            chooseTarget(code) {
                if (code === this.locale || this.switching) {
                    return
                }

                const from = this.locale

                this.switching = true
                window.rgAdminSiteTextsRefocus = true

                // On success the server draws the new language and this component is replaced.
                Promise.resolve(this.server().$set('locale', code)).catch(() => {
                    this.server().$set('locale', from, false)
                    this.switching = false
                    delete window.rgAdminSiteTextsRefocus
                    this.toast('The language was not switched: the server did not answer. Try again.', 'error')
                })
            },
            toast(message, tone = 'success') {
                this.notify('rg-admin-toast', { message, tone })
            },
        }))

        window.Alpine ? register() : document.addEventListener('alpine:init', register)
    })()
</script>
