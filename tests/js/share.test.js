import { beforeEach, describe, expect, it, vi } from 'vitest';
import { component, html, load, override, settle } from './support.js';

// The browser's share sheet, its question whether it takes files, its clipboard and whether a pointer is coarse (a
// phone): each test names what this browser has.
const browser = ({ share = null, canShare = null, coarse = false, clipboard = null, secure = true } = {}) => {
    override(navigator, 'share', share ?? undefined);
    override(navigator, 'canShare', canShare ?? undefined);
    override(navigator, 'clipboard', clipboard ?? undefined);
    override(window, 'isSecureContext', secure);
    vi.stubGlobal('matchMedia', (query) => ({ matches: query === '(pointer: coarse)' && coarse }));
};

const pictureFetch = (type = 'image/jpeg', { ok = true } = {}) => {
    const fetch = vi.fn(async () => ({ ok, blob: async () => new Blob(['picture'], { type }) }));
    vi.stubGlobal('fetch', fetch);

    return fetch;
};

class FakeClipboardItem {
    constructor(items) {
        this.items = items;
    }
}

const shareLink = () => html('<a href="https://x.example/share?text=hi" data-picture-copied="Copied — paste it" data-picture-open="Open X">X</a>');

const clickOn = (link, handler) => {
    let clicked;
    link.addEventListener('click', (event) => {
        clicked = event;
        handler(event);
    });
    link.dispatchEvent(new MouseEvent('click', { cancelable: true }));

    return clicked;
};

describe('share', () => {
    beforeEach(async () => {
        await load('share');
    });

    describe('the system share sheet', () => {
        const native = () => component(window.rgNativeShare({ title: 'A post', text: 'Look', url: 'https://tits.guru/p/1' }));

        it('is offered only where the browser has one', () => {
            browser({ share: vi.fn() });
            expect(native().supported).toBe(true);

            browser();
            expect(native().supported).toBe(false);
        });

        it('shares the title, text and link, and says it was shared', async () => {
            const share = vi.fn(async () => {});
            browser({ share });
            const sheet = native();

            await sheet.share();

            expect(share).toHaveBeenCalledWith({ title: 'A post', text: 'Look', url: 'https://tits.guru/p/1' });
            expect(sheet.$dispatch).toHaveBeenCalledWith('rg-shared');
        });

        it('shares the picture itself, captioned with the text and the link, where the sheet takes files', async () => {
            const share = vi.fn(async () => {});
            browser({ share, canShare: () => true });
            const picture = new File(['x'], 'post.jpg', { type: 'image/jpeg' });

            await native().share(picture);

            expect(share).toHaveBeenCalledWith({ files: [picture], title: 'A post', text: 'Look https://tits.guru/p/1' });
        });

        it('shares the link where the sheet takes no files', async () => {
            const share = vi.fn(async () => {});
            browser({ share, canShare: () => false });

            await native().share(new File(['x'], 'post.jpg', { type: 'image/jpeg' }));

            expect(share).toHaveBeenCalledWith({ title: 'A post', text: 'Look', url: 'https://tits.guru/p/1' });
        });

        it('says nothing when the person closes the sheet', async () => {
            browser({ share: vi.fn(async () => {
                throw new DOMException('Cancelled', 'AbortError');
            }) });
            const sheet = native();

            await expect(sheet.share()).resolves.toBeUndefined();
            expect(sheet.$dispatch).not.toHaveBeenCalled();
        });
    });

    describe('the buttons whose apps take a picture', () => {
        const buttons = (options = {}) => component(window.rgSharePicture({ pictureUrl: '/media/1.jpg', fileName: 'post-1', title: 'A post', text: 'Look', ...options }));

        it('fetches the picture once they come into view, named for the post', async () => {
            browser({ share: vi.fn(), canShare: () => true, coarse: true });
            const fetch = pictureFetch('image/webp');
            const share = buttons();

            await share.prepare();

            expect(fetch).toHaveBeenCalledWith('/media/1.jpg', { credentials: 'same-origin' });
            expect(share.picture.name).toBe('post-1.webp');
            expect(share.picture.type).toBe('image/webp');
        });

        it.each([
            ['image/jpeg', 'jpg'],
            ['image/png', 'png'],
            ['image/gif', 'gif'],
            ['image/avif', 'jpg'],
        ])('names a %s picture with .%s', async (type, extension) => {
            browser();
            pictureFetch(type);
            const share = buttons();

            await share.prepare();

            expect(share.picture.name).toBe(`post-1.${extension}`);
        });

        it('stays the plain links without a picture to fetch, or one that is not a picture', async () => {
            browser();
            const fetch = pictureFetch('text/html');
            const none = buttons({ pictureUrl: null });
            const notPicture = buttons();

            await none.prepare();
            await notPicture.prepare();

            expect(fetch).toHaveBeenCalledTimes(1);
            expect(none.picture).toBeNull();
            expect(notPicture.picture).toBeNull();
        });

        it('stays the plain links when the picture cannot be fetched', async () => {
            browser();
            pictureFetch('image/jpeg', { ok: false });
            const share = buttons();

            await share.prepare();

            expect(share.picture).toBeNull();
        });

        it('opens a phone’s share sheet with the picture, and tells the tracker it was shared', async () => {
            const share = vi.fn(async () => {});
            browser({ share, canShare: () => true, coarse: true });
            pictureFetch();
            const buttonsData = buttons();
            await buttonsData.prepare();

            const event = clickOn(shareLink(), (clicked) => buttonsData.sharePicture(clicked));
            await settle();

            expect(event.defaultPrevented).toBe(true);
            expect(share).toHaveBeenCalledWith({ files: [buttonsData.picture], title: 'A post', text: 'Look' });
            expect(buttonsData.$dispatch).toHaveBeenCalledWith('rg-shared');
        });

        it('follows the link in a new tab when the sheet fails, but not when the person closes it', async () => {
            const opened = {};
            const open = vi.fn(() => opened);
            vi.stubGlobal('open', open);
            const share = vi.fn()
                .mockRejectedValueOnce(new DOMException('Cancelled', 'AbortError'))
                .mockRejectedValueOnce(new DOMException('No', 'NotAllowedError'));
            browser({ share, canShare: () => true, coarse: true });
            pictureFetch();
            const buttonsData = buttons();
            await buttonsData.prepare();
            const link = shareLink();
            link.addEventListener('click', (event) => buttonsData.sharePicture(event));

            link.dispatchEvent(new MouseEvent('click', { cancelable: true }));
            await settle();
            expect(open).not.toHaveBeenCalled();

            link.dispatchEvent(new MouseEvent('click', { cancelable: true }));
            await settle();
            expect(open).toHaveBeenCalledWith('https://x.example/share?text=hi', '_blank');
            expect(opened.opener).toBeNull();
        });

        it('offers the link to click when the browser blocks the new tab', async () => {
            vi.stubGlobal('open', vi.fn(() => null));
            browser({ share: vi.fn(async () => {
                throw new DOMException('No', 'NotAllowedError');
            }), canShare: () => true, coarse: true });
            pictureFetch();
            const buttonsData = buttons();
            await buttonsData.prepare();

            clickOn(shareLink(), (event) => buttonsData.sharePicture(event));
            await settle();

            expect(buttonsData.offer).toEqual({ href: 'https://x.example/share?text=hi', open: 'Open X', message: null });
        });

        describe('on a computer', () => {
            const withClipboard = (write) => {
                vi.stubGlobal('ClipboardItem', FakeClipboardItem);
                browser({ share: vi.fn(), canShare: () => true, coarse: false, clipboard: { write } });
            };

            it('copies a PNG picture as it is, and offers to open the app to paste it', async () => {
                const write = vi.fn(async () => {});
                withClipboard(write);
                pictureFetch('image/png');
                const buttonsData = buttons();
                await buttonsData.prepare();

                const event = clickOn(shareLink(), (clicked) => buttonsData.sharePicture(clicked));
                await settle();

                expect(event.defaultPrevented).toBe(true);
                const [[item]] = write.mock.calls[0];
                expect(item.items['image/png'].type).toBe('image/png');
                expect(buttonsData.offer).toEqual({ href: 'https://x.example/share?text=hi', open: 'Open X', message: 'Copied — paste it' });
            });

            it('makes a PNG of another picture first: the clipboard takes PNG only', async () => {
                withClipboard(vi.fn(async () => {}));
                const bitmap = { width: 4, height: 3, close: vi.fn() };
                vi.stubGlobal('createImageBitmap', vi.fn(async () => bitmap));
                const drawImage = vi.fn();
                let canvas = null;
                vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage });
                vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(function (done, type) {
                    canvas = this;
                    done(new Blob(['png'], { type }));
                });
                pictureFetch('image/jpeg');
                const buttonsData = buttons();

                await buttonsData.prepare();

                expect(buttonsData.clipboardPicture.type).toBe('image/png');
                // As large as the picture: a canvas of its own size would cut or pad it.
                expect([canvas.width, canvas.height]).toEqual([4, 3]);
                expect(drawImage).toHaveBeenCalledWith(bitmap, 0, 0);
                expect(bitmap.close).toHaveBeenCalled();
            });

            it('stays the plain link where the picture cannot be made a PNG', async () => {
                withClipboard(vi.fn(async () => {}));
                vi.stubGlobal('createImageBitmap', vi.fn(async () => ({ width: 1, height: 1, close() {} })));
                vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage() {} });
                vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done) => done(null));
                pictureFetch('image/jpeg');
                const buttonsData = buttons();
                await buttonsData.prepare();

                const event = clickOn(shareLink(), (clicked) => buttonsData.sharePicture(clicked));

                expect(buttonsData.clipboardPicture).toBeNull();
                expect(event.defaultPrevented).toBe(false);
            });

            it('follows the link when the clipboard refuses the picture', async () => {
                const open = vi.fn(() => ({}));
                vi.stubGlobal('open', open);
                withClipboard(vi.fn(async () => {
                    throw new DOMException('No', 'NotAllowedError');
                }));
                pictureFetch('image/png');
                const buttonsData = buttons();
                await buttonsData.prepare();

                clickOn(shareLink(), (event) => buttonsData.sharePicture(event));
                await settle();

                expect(open).toHaveBeenCalledWith('https://x.example/share?text=hi', '_blank');
            });

            it('stays the plain link on a page that may not use the clipboard', async () => {
                vi.stubGlobal('ClipboardItem', FakeClipboardItem);
                browser({ clipboard: { write: vi.fn() }, secure: false });
                pictureFetch('image/png');
                const buttonsData = buttons();
                await buttonsData.prepare();

                const event = clickOn(shareLink(), (clicked) => buttonsData.sharePicture(clicked));

                expect(event.defaultPrevented).toBe(false);
                expect(buttonsData.offer).toBeNull();
            });
        });

        it('stays the plain link while the picture is not ready', () => {
            browser({ share: vi.fn(), canShare: () => true, coarse: true });
            const buttonsData = buttons();

            const event = clickOn(shareLink(), (clicked) => buttonsData.sharePicture(clicked));

            expect(event.defaultPrevented).toBe(false);
        });

        it('hides the offer only after its link has been followed', () => {
            vi.useFakeTimers();
            const buttonsData = buttons();
            buttonsData.offer = { href: '#', open: 'Open', message: null };

            buttonsData.dismissOffer();
            expect(buttonsData.offer).not.toBeNull();

            vi.runAllTimers();
            expect(buttonsData.offer).toBeNull();
        });
    });
});
