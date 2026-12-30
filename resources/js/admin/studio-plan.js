import { windowBars } from './placement.js';

/*
 * The browser's half of a publication's editor (CreateStudioPlan, EditStudioPlan, filament.pages.studio-plan): the
 * stores its parts share, the Post step's media and the author's picker.
 */

/*
 * The stores the editor's parts share, each made once:
 *
 * - rgStudioPost: whether the post or its thread is on its way, or about to be written again — Write the thread
 *   again waits (busy) — and whether the post's own request is, the final fields read-only and the analysis line
 *   waiting meanwhile (writing): StudioPlanTextSuggestionsCard.
 * - rgPostVotes: whether the post votes have a change not saved: the step's Back, Continue and steps ask first
 *   (StudioPlanPostVotesEditor).
 * - rgCommentVotes: the comment votes as set on the Discussion step, for the parts of the page drawn by others —
 *   each comment's counts on the tree, the comment whose breakdown is open, all of them in a few words for the
 *   Generate strip, and whether a change can't be saved, which the step's Back, Continue and steps ask about before
 *   leaving — and, from the discussion editor, whether a generation is on its way, while which the Timing tab moves
 *   no comment (StudioPlanDiscussionVotesEditor).
 */
export function registerStudioPlanStores(Alpine) {
    if (! Alpine.store('rgStudioPost')) {
        Alpine.store('rgStudioPost', { busy: false, writing: false });
    }

    if (! Alpine.store('rgPostVotes')) {
        Alpine.store('rgPostVotes', { unsaved: false });
    }

    if (! Alpine.store('rgCommentVotes')) {
        Alpine.store('rgCommentVotes', { nodes: {}, selected: null, unsaved: false, status: null, generating: false });
    }
}

// Whether a link is complete enough to send: a web address with a dotted host, its port and a punycode or non-Latin
// name included, or with a server's bare address. The server holds it to the real rules.
export const completeLink = (url) => /^https?:\/\/(?:\d{1,3}(?:\.\d{1,3}){3}|\[[\da-f:.]+\]|[^\s/?#:]+\.[^\s/?#:.]{2,})(?::\d{1,5})?(?:[/?#]\S*)?$/i.test(url);

// What a chosen file is, by what the browser says it is, as the upload form tells one: a photo, or a video or GIF the
// media queue takes.
export const fileKind = (file) => (file.type.startsWith('video/') || file.type === 'image/gif' || file.type === 'application/mp4' ? 'video' : 'photo');

// Where the author's panel opens, and how tall it may be: under the trigger, or over it when the bar at the window's
// foot leaves more room there; never under 160 nor over 380.
export function authorPanelRoom(box, { ceiling, floor }) {
    const below = floor - box.bottom - 16;
    const above = box.top - ceiling - 16;
    const upward = below < 380 && above > below;

    return { upward, room: Math.max(160, Math.min(380, upward ? above : below)) };
}

/*
 * The Persona the post is published as: the chosen one on a trigger, the others found from a search in a panel under
 * it — or over it, when the bar at the window's foot leaves more room there.
 */
export const studioAuthorPicker = () => ({
    open: false,
    upward: false,
    room: 380,
    toggle() {
        if (! this.open) {
            Object.assign(this, authorPanelRoom(this.$refs.trigger.getBoundingClientRect(), windowBars()));
        }

        this.open = ! this.open;

        if (this.open) {
            this.$nextTick(() => document.getElementById('rg-admin-studio-author-search')?.focus());
        }
    },
});

/*
 * The Post step's media (filament.pages.studio-plan.media): the preview of a chosen file at once — a video's frame
 * from where its poster will be taken — in place of where photos come from until the upload is over, the upload's
 * progress, and an import's, announced as `rg-studio-photo-phase` to the analysis card beside it and to Continue. One
 * photo at a time: nothing new is taken while one is on its way. A link is sent only once it is a whole address, and
 * never twice running.
 *
 * The page passes the longest and largest video it takes, and what is said of one past them.
 */
export const studioMedia = (config) => ({
    phase: '',
    progress: 0,
    name: '',
    // The chosen file's address, kept until another is chosen — an image losing it would blank before it hides.
    preview: null,
    // What was chosen: a photo, or a video or GIF the media queue takes.
    kind: 'photo',
    previewing: false,
    // A video refused before a byte is sent — too long or too large — as the upload form refuses one.
    refusal: '',
    maxVideoSeconds: config.maxVideoSeconds,
    maxVideoBytes: config.maxVideoBytes,
    // Whether the plan has a saved photo, as the server last said.
    saved: false,
    dragging: false,
    imported: { link: '' },
    incomplete: { link: false },
    // Undoes the watch watchStart() puts on the start of an upload.
    stopWatchingStart: null,
    destroy() {
        this.stopWatchingStart?.();
    },
    // An upload whose start the server never answered — a dropped connection — calls back nothing of $wire.upload's:
    // without this the photo would stay "uploading" for good. It is taken out of Livewire's queue too, or the next one
    // would wait behind it.
    watchStart() {
        this.stopWatchingStart = this.$wire.$intercept('_startUpload', ({ onFailure, onError }) => {
            onFailure(() => { this.$wire.cancelUpload('photo'); this.finish(); });
            onError(() => { this.$wire.cancelUpload('photo'); this.finish(); });
        });
    },
    get busy() {
        return this.phase !== '';
    },
    begin(phase) {
        this.phase = phase;
        window.dispatchEvent(new CustomEvent('rg-studio-photo-phase', { detail: { phase } }));
    },
    finish(ok = true) {
        this.progress = 0;
        this.begin('');

        // The photo the server kept may still be loading: the chosen file stays in its place until it has.
        const kept = this.$refs.kept;

        // A video the server kept and is processing has nothing to play yet: its chosen frame stays until it has. One
        // the server refused — too long, not a video — is gone: the choice comes back with what was wrong, and
        // nothing is left showing that cannot be removed.
        if (ok && this.previewing && this.kind === 'video' && ! kept && this.$root.querySelector('[data-testid=studio-plan-video-processing]')) {
            return;
        }

        if (! this.previewing || ! kept || kept.tagName !== 'IMG' || kept.complete) {
            this.previewing = false;

            return;
        }

        kept.addEventListener('load', () => this.previewing = false, { once: true });
        kept.addEventListener('error', () => this.previewing = false, { once: true });
    },
    send(file) {
        this.dragging = false;

        if (! file || this.busy) {
            return;
        }

        if (this.preview) {
            URL.revokeObjectURL(this.preview);
        }

        this.refusal = '';
        this.name = file.name;
        this.kind = fileKind(file);

        if (this.kind === 'video' && file.size > this.maxVideoBytes) {
            this.refusal = config.tooLarge;

            return;
        }

        // A clip's length is known from its metadata before a byte is sent: one too long is refused here, as the
        // upload form refuses it, rather than after a long upload.
        if (this.kind === 'video' && file.type !== 'image/gif') {
            const probe = document.createElement('video');
            const source = URL.createObjectURL(file);
            probe.preload = 'metadata';
            probe.onloadedmetadata = () => {
                URL.revokeObjectURL(source);

                if (Number.isFinite(probe.duration) && probe.duration > this.maxVideoSeconds + 0.5) {
                    this.refusal = config.tooLong;

                    return;
                }

                this.upload(file);
            };
            probe.onerror = () => { URL.revokeObjectURL(source); this.upload(file); };
            probe.src = source;

            return;
        }

        this.upload(file);
    },
    upload(file) {
        if (this.busy) {
            return;
        }

        this.preview = URL.createObjectURL(file);

        // A video shows its own frame from where its poster will be taken; a GIF shows as itself.
        if (this.kind === 'video' && file.type !== 'image/gif') {
            const source = this.preview;
            this.preview = null;
            this.frameOf(source).then((frame) => { this.preview = frame; });
        }

        this.previewing = true;
        this.begin('uploading');
        this.$wire.upload('photo', file, () => this.$nextTick(() => this.finish(true)), () => this.finish(false), (event) => {
            this.progress = event.detail.progress;

            if (this.progress >= 100 && this.phase === 'uploading') {
                this.begin('processing');
            }
        }, () => this.finish());
    },
    // A frame of a chosen video, a tenth of the way in and at most three seconds — where the server takes the poster —
    // as a picture's address; null when the browser cannot play it.
    frameOf(source) {
        return new Promise((resolve) => {
            const video = document.createElement('video');
            const done = (frame) => { URL.revokeObjectURL(source); video.removeAttribute('src'); resolve(frame); };
            video.muted = true;
            video.playsInline = true;
            video.preload = 'auto';
            video.addEventListener('loadedmetadata', () => { video.currentTime = Math.min(3, (video.duration || 0) / 10); }, { once: true });
            video.addEventListener('seeked', () => {
                try {
                    const canvas = document.createElement('canvas');
                    canvas.width = video.videoWidth;
                    canvas.height = video.videoHeight;
                    canvas.getContext('2d').drawImage(video, 0, 0);
                    done(canvas.toDataURL('image/jpeg', 0.85));
                } catch {
                    done(null);
                }
            }, { once: true });
            video.addEventListener('error', () => done(null), { once: true });
            video.src = source;
        });
    },
    importFrom(source, value) {
        const url = (value ?? '').trim();

        this.incomplete[source] = url !== '' && ! completeLink(url);

        if (this.busy || url === '' || this.incomplete[source] || this.imported[source] === url) {
            return;
        }

        this.imported[source] = url;
        this.begin('importing');
        // A request that failed answered nothing — no error, no Try again — so the address is forgotten, or the same
        // one could never be sent again.
        this.$wire.importImage(source)
            .catch(() => { this.imported[source] = ''; })
            .finally(() => this.finish());
    },
    retry() {
        this.begin('importing');
        this.$wire.retryImport().finally(() => this.finish());
    },
});
