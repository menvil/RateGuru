import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    authorPanelRoom,
    completeLink,
    fileKind,
    registerStudioPlanStores,
    studioAuthorPicker,
    studioMedia,
} from '../../../resources/js/admin/studio-plan.js';
import { box, component, html, override, settle, sized, stubAlpine } from '../support.js';

const SETTINGS = { maxVideoSeconds: 60, maxVideoBytes: 1000, tooLarge: 'Choose a video of 1 KB or less.', tooLong: 'This video is longer than 60 seconds.' };

const file = (name, type, size = 10) => new File(['x'.repeat(size)], name, { type });

describe('a publication’s editor', () => {
    describe('what it counts with', () => {
        it.each([
            ['https://example.com/photo.jpg', true],
            ['http://example.com/photo.jpg', true],
            ['https://example.com:8080/a?b#c', true],
            ['https://xn--e1afmkfd.xn--p1ai/photo', true],
            ['https://пример.рф/photo', true],
            ['http://93.184.216.4/p/a.jpg', true],
            ['https://[2001:db8::1]:8080/a', true],
            ['http://localhost/photo', false],
            ['http://example', false],
            ['https://example.c/photo', false],
            ['http://1.2.3/x', false],
            ['ftp://a.com', false],
            ['https://exa mple.com', false],
            ['https://example.com/a b.jpg', false],
        ])('takes %s as a whole link: %s', (url, whole) => {
            expect(completeLink(url)).toBe(whole);
        });

        it.each([
            ['video/mp4', 'video'],
            ['image/gif', 'video'],
            ['application/mp4', 'video'],
            ['image/jpeg', 'photo'],
        ])('takes a %s file as a %s', (type, kind) => {
            expect(fileKind({ type })).toBe(kind);
        });

        it('opens the author’s panel under its trigger, never over 380 tall', () => {
            expect(authorPanelRoom({ top: 100, bottom: 130 }, { ceiling: 0, floor: 768 })).toEqual({ upward: false, room: 380 });
        });

        it('opens it over the trigger when the bar at the foot leaves more room there', () => {
            expect(authorPanelRoom({ top: 600, bottom: 630 }, { ceiling: 0, floor: 768 })).toEqual({ upward: true, room: 380 });
        });

        it('never makes it under 160 tall', () => {
            expect(authorPanelRoom({ top: 100, bottom: 130 }, { ceiling: 0, floor: 300 })).toEqual({ upward: false, room: 160 });
        });
    });

    describe('the stores its parts share', () => {
        it('are made with nothing on its way and nothing unsaved', () => {
            const alpine = stubAlpine();

            registerStudioPlanStores(window.Alpine);

            expect(alpine.stores).toEqual({
                rgStudioPost: { busy: false, writing: false },
                rgPostVotes: { unsaved: false },
                rgCommentVotes: { nodes: {}, selected: null, unsaved: false, status: null, generating: false },
            });
        });

        it('are made once, a part that registers them again keeping what they hold', () => {
            const alpine = stubAlpine();
            registerStudioPlanStores(window.Alpine);
            alpine.stores.rgStudioPost.busy = true;
            alpine.stores.rgPostVotes.unsaved = true;
            alpine.stores.rgCommentVotes.selected = 4;

            registerStudioPlanStores(window.Alpine);

            expect([alpine.stores.rgStudioPost.busy, alpine.stores.rgPostVotes.unsaved, alpine.stores.rgCommentVotes.selected]).toEqual([true, true, 4]);
        });
    });

    describe('the author’s picker', () => {
        const picker = (at) => {
            const trigger = html('<button></button>');
            trigger.getBoundingClientRect = box(at);

            return component(studioAuthorPicker(), { $refs: { trigger } });
        };

        it('opens its panel where there is room for it and focuses the search', () => {
            const search = html('<input id="rg-admin-studio-author-search">');
            const data = picker({ top: 600, bottom: 630 });

            data.toggle();

            expect([data.open, data.upward, data.room]).toEqual([true, true, 380]);
            expect(document.activeElement).toBe(search);
        });

        it('closes on the next toggle, where it was', () => {
            const data = picker({ top: 600, bottom: 630 });
            data.toggle();

            data.$refs.trigger.getBoundingClientRect = box({ top: 100, bottom: 130 });
            data.toggle();

            expect([data.open, data.upward]).toEqual([false, true]);
        });
    });

    describe('the Post step’s media', () => {
        let phases;
        let videos;

        beforeEach(() => {
            phases = [];
            window.addEventListener('rg-studio-photo-phase', (event) => phases.push(event.detail.phase));
            override(URL, 'createObjectURL', vi.fn(() => 'blob:chosen'));
            override(URL, 'revokeObjectURL', vi.fn());

            // The video elements made to read a clip, for the test to tell what the browser read of it.
            videos = [];
            const create = document.createElement.bind(document);
            vi.spyOn(document, 'createElement').mockImplementation((name, options) => {
                const element = create(name, options);

                if (name === 'video') {
                    videos.push(element);
                }

                return element;
            });
        });

        // The step as filament.pages.studio-plan.media draws it, with `kept` the photo or video the server kept, if any.
        const media = ({ kept = null, processing = false } = {}) => {
            const root = html(`<div>${processing ? '<p data-testid="studio-plan-video-processing"></p>' : ''}</div>`);
            const uploads = [];
            const $wire = {
                upload: vi.fn((name, chosen, finished, failed, progress, cancelled) => uploads.push({ finished, failed, progress, cancelled })),
                cancelUpload: vi.fn(),
                importImage: vi.fn(async () => undefined),
                retryImport: vi.fn(async () => undefined),
                $intercept: vi.fn(),
            };
            const data = component(studioMedia(SETTINGS), { $root: root, $refs: { kept: kept === null ? undefined : html(kept, root) }, $wire });

            return { data, $wire, uploads, root };
        };

        it('sends a photo at once, showing it and saying it is uploading', () => {
            const { data, $wire } = media();
            const photo = file('dog.jpg', 'image/jpeg');

            data.send(photo);

            expect($wire.upload).toHaveBeenCalledWith('photo', photo, expect.any(Function), expect.any(Function), expect.any(Function), expect.any(Function));
            expect([data.name, data.kind, data.preview, data.previewing, data.phase, data.busy]).toEqual(['dog.jpg', 'photo', 'blob:chosen', true, 'uploading', true]);
            expect(phases).toEqual(['uploading']);
        });

        it('says the upload is processing once every byte is sent, and is done once the server answers', () => {
            const { data, uploads } = media();
            data.send(file('dog.jpg', 'image/jpeg'));

            uploads[0].progress({ detail: { progress: 40 } });
            expect([data.progress, data.phase]).toEqual([40, 'uploading']);

            uploads[0].progress({ detail: { progress: 100 } });
            uploads[0].progress({ detail: { progress: 100 } });
            expect(phases).toEqual(['uploading', 'processing']);

            uploads[0].finished();

            expect([data.progress, data.phase, data.previewing]).toEqual([0, '', false]);
            expect(phases.at(-1)).toBe('');
        });

        it('takes nothing new while one is on its way, and nothing at all for no file', () => {
            const { data, $wire } = media();
            data.dragging = true;

            data.send(null);
            expect(data.dragging).toBe(false);

            data.send(file('one.jpg', 'image/jpeg'));
            data.send(file('two.jpg', 'image/jpeg'));
            data.upload(file('three.jpg', 'image/jpeg'));

            expect($wire.upload).toHaveBeenCalledTimes(1);
            expect(data.name).toBe('one.jpg');
        });

        it('lets go of the last file chosen when another is', () => {
            const { data, uploads } = media();
            data.send(file('one.jpg', 'image/jpeg'));
            uploads[0].failed();

            data.send(file('two.jpg', 'image/jpeg'));

            expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:chosen');
            expect(data.name).toBe('two.jpg');
        });

        it('finishes a cancelled upload too', () => {
            const { data, uploads } = media();
            data.send(file('one.jpg', 'image/jpeg'));

            uploads[0].cancelled();

            expect(data.busy).toBe(false);
        });

        it('refuses a video too large before a byte is sent', () => {
            const { data, $wire } = media();

            data.send(file('long.mp4', 'video/mp4', 2000));

            expect(data.refusal).toBe(SETTINGS.tooLarge);
            expect($wire.upload).not.toHaveBeenCalled();
        });

        it('refuses a video too long once the browser has read its length', () => {
            const { data, $wire } = media();

            data.send(file('long.mp4', 'video/mp4'));
            const [probe] = videos;
            sized(probe, { duration: 61 });
            probe.onloadedmetadata();

            expect(data.refusal).toBe(SETTINGS.tooLong);
            expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:chosen');
            expect($wire.upload).not.toHaveBeenCalled();
        });

        it('sends a video short enough, its preview the frame its poster will be taken from', async () => {
            override(HTMLCanvasElement.prototype, 'getContext', () => ({ drawImage: vi.fn() }));
            override(HTMLCanvasElement.prototype, 'toDataURL', () => 'data:image/jpeg;base64,frame');
            const { data, $wire } = media();

            data.send(file('clip.mp4', 'video/mp4'));
            const [probe] = videos;
            sized(probe, { duration: 60.4 });
            probe.onloadedmetadata();

            expect($wire.upload).toHaveBeenCalled();
            expect(data.preview).toBeNull();

            const frame = videos[1];
            sized(frame, { duration: 50 });
            frame.dispatchEvent(new Event('loadedmetadata'));
            expect(frame.currentTime).toBe(3);

            frame.dispatchEvent(new Event('seeked'));
            await settle();

            expect(data.preview).toBe('data:image/jpeg;base64,frame');
        });

        it('takes a frame a tenth of the way into a short clip', () => {
            const { data } = media();
            data.kind = 'video';
            data.upload(file('clip.mp4', 'video/mp4'));

            const frame = videos[0];
            sized(frame, { duration: 12 });
            frame.dispatchEvent(new Event('loadedmetadata'));

            expect(frame.currentTime).toBeCloseTo(1.2);
        });

        it('sends a video whose length the browser cannot read, with no frame for one it cannot draw', async () => {
            const { data, $wire } = media();

            data.send(file('clip.mp4', 'video/mp4'));
            videos[0].onerror();
            expect($wire.upload).toHaveBeenCalled();

            videos[1].dispatchEvent(new Event('seeked'));
            await settle();
            expect(data.preview).toBeNull();
        });

        it('shows no frame of a video the browser cannot play', async () => {
            const { data } = media();
            data.send(file('clip.mp4', 'video/mp4'));
            videos[0].onerror();

            videos[1].dispatchEvent(new Event('error'));
            await settle();

            expect(data.preview).toBeNull();
            expect(URL.revokeObjectURL).toHaveBeenCalledTimes(2);
        });

        it('sends a GIF as the video it is, showing it as itself', () => {
            const { data, $wire } = media();

            data.send(file('dance.gif', 'image/gif'));

            expect(videos).toEqual([]);
            expect([data.kind, data.preview]).toEqual(['video', 'blob:chosen']);
            expect($wire.upload).toHaveBeenCalled();
        });

        describe('once the upload is over', () => {
            it('keeps the chosen photo in place until the one the server kept has loaded', () => {
                const { data, uploads, root } = media({ kept: '<img>' });
                const kept = root.querySelector('img');
                sized(kept, { complete: false });
                data.send(file('dog.jpg', 'image/jpeg'));

                uploads[0].finished();
                expect(data.previewing).toBe(true);

                kept.dispatchEvent(new Event('load'));
                expect(data.previewing).toBe(false);
            });

            it('lets the chosen photo go when the kept one cannot load either', () => {
                const { data, uploads, root } = media({ kept: '<img>' });
                const kept = root.querySelector('img');
                sized(kept, { complete: false });
                data.send(file('dog.jpg', 'image/jpeg'));
                uploads[0].finished();

                kept.dispatchEvent(new Event('error'));

                expect(data.previewing).toBe(false);
            });

            it('lets it go at once when the kept one has loaded already, or is a video', () => {
                const loaded = media({ kept: '<img>' });
                sized(loaded.root.querySelector('img'), { complete: true });
                loaded.data.send(file('dog.jpg', 'image/jpeg'));
                loaded.uploads[0].finished();

                const video = media({ kept: '<video></video>' });
                video.data.send(file('dance.gif', 'image/gif'));
                video.uploads[0].finished();

                expect([loaded.data.previewing, video.data.previewing]).toEqual([false, false]);
            });

            it('keeps a video’s chosen frame while the server processes it', () => {
                const { data, uploads } = media({ processing: true });
                data.send(file('dance.gif', 'image/gif'));

                uploads[0].finished();

                expect([data.previewing, data.phase]).toEqual([true, '']);
            });

            it('lets the frame go of a video the server refused', () => {
                const { data, uploads } = media({ processing: true });
                data.send(file('dance.gif', 'image/gif'));

                uploads[0].failed();

                expect(data.previewing).toBe(false);
            });
        });

        describe('an upload whose start the server never answered', () => {
            it('is taken out of Livewire’s queue and finished, failed or in error', () => {
                const undo = vi.fn();
                const { data, $wire } = media();
                const handlers = {};
                $wire.$intercept.mockImplementation((name, callback) => {
                    callback({ onFailure: (handler) => (handlers.failure = handler), onError: (handler) => (handlers.error = handler) });

                    return undo;
                });
                data.watchStart();
                expect($wire.$intercept).toHaveBeenCalledWith('_startUpload', expect.any(Function));

                data.send(file('dog.jpg', 'image/jpeg'));
                handlers.failure();
                expect($wire.cancelUpload).toHaveBeenCalledWith('photo');
                expect(data.busy).toBe(false);

                data.send(file('cat.jpg', 'image/jpeg'));
                handlers.error();
                expect($wire.cancelUpload).toHaveBeenCalledTimes(2);
                expect(data.busy).toBe(false);

                data.destroy();
                expect(undo).toHaveBeenCalled();
            });

            it('leaves nothing to undo when it was never watched', () => {
                expect(() => media().data.destroy()).not.toThrow();
            });
        });

        describe('a photo from a link', () => {
            it('sends a whole link once, saying it is importing until the server answers', async () => {
                const { data, $wire } = media();

                data.importFrom('link', ' https://example.com/dog.jpg ');

                expect($wire.importImage).toHaveBeenCalledWith('link');
                expect([data.phase, data.imported.link, data.incomplete.link]).toEqual(['importing', 'https://example.com/dog.jpg', false]);

                await settle();
                expect(data.busy).toBe(false);

                data.importFrom('link', 'https://example.com/dog.jpg');
                expect($wire.importImage).toHaveBeenCalledTimes(1);
            });

            it('waits for a link that is not whole yet, saying so, and sends nothing for none', () => {
                const { data, $wire } = media();

                data.importFrom('link', 'https://example');
                expect(data.incomplete.link).toBe(true);

                data.importFrom('link', '   ');
                data.importFrom('link', undefined);
                expect(data.incomplete.link).toBe(false);

                expect($wire.importImage).not.toHaveBeenCalled();
            });

            it('sends nothing while a photo is on its way', () => {
                const { data, $wire } = media();
                data.send(file('dog.jpg', 'image/jpeg'));

                data.importFrom('link', 'https://example.com/dog.jpg');

                expect($wire.importImage).not.toHaveBeenCalled();
            });

            it('forgets a link whose request failed, so it can be sent again', async () => {
                const { data, $wire } = media();
                $wire.importImage.mockRejectedValueOnce(new Error('offline'));

                data.importFrom('link', 'https://example.com/dog.jpg');
                await settle();

                expect([data.imported.link, data.busy]).toEqual(['', false]);

                data.importFrom('link', 'https://example.com/dog.jpg');
                expect($wire.importImage).toHaveBeenCalledTimes(2);
            });

            it('tries an import again on asking', async () => {
                const { data, $wire } = media();

                data.retry();
                expect([$wire.retryImport.mock.calls.length, data.phase]).toEqual([1, 'importing']);

                await settle();
                expect(data.busy).toBe(false);
            });
        });
    });
});
