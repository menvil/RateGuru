import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load, stubAlpine } from './support.js';

// A video as a browser plays it: jsdom plays nothing, so play() and pause() say what they did, as events.
const fakeVideo = () => {
    const video = html('<video tabindex="-1"></video>');
    let paused = true;

    Object.defineProperty(video, 'paused', { get: () => paused });
    video.play = vi.fn(async () => {
        paused = false;
        video.dispatchEvent(new Event('play'));
    });
    video.pause = vi.fn(() => {
        paused = true;
        video.dispatchEvent(new Event('pause'));
    });

    return video;
};

// The page's IntersectionObservers: each test says how much of the video is on screen.
const observers = () => {
    const made = [];

    vi.stubGlobal('IntersectionObserver', class {
        constructor(callback, options) {
            this.callback = callback;
            this.options = options;
            this.disconnect = vi.fn();
            made.push(this);
        }

        observe(element) {
            this.element = element;
        }
    });

    return {
        loader: () => made[0],
        player: () => made[1],
        near: () => made[0].callback([{ isIntersecting: true }]),
        seen: (ratio) => made[1].callback([{ isIntersecting: ratio > 0, intersectionRatio: ratio }]),
    };
};

const reducedMotion = (reduce) => vi.stubGlobal('matchMedia', (query) => ({ matches: query === '(prefers-reduced-motion: reduce)' && reduce }));

describe('post-video', () => {
    let alpine;
    let video;
    let screen;

    const player = (options = {}) => {
        const root = html('<figure></figure>');
        root.append(video);
        const made = alpine.make('rgPostVideo', { src: '/media/v.mp4', poster: '/media/v.jpg', ...options }, { $root: root, $refs: { video } });
        made.init();

        return made;
    };

    beforeEach(async () => {
        alpine = stubAlpine();
        await load('post-video');
        document.dispatchEvent(new Event('alpine:init'));
        video = fakeVideo();
        screen = observers();
        reducedMotion(false);
    });

    it('starts muted and loads nothing while far from the screen', () => {
        player();

        expect(video.muted).toBe(true);
        expect(video.getAttribute('poster')).toBeNull();
        expect(video.getAttribute('src')).toBeNull();
    });

    it('sets its poster as it comes near the screen, and its file only when played', () => {
        player();

        screen.near();

        expect(video.getAttribute('poster')).toBe('/media/v.jpg');
        expect(video.getAttribute('src')).toBeNull();
        expect(screen.loader().disconnect).toHaveBeenCalled();
        expect(screen.loader().options).toEqual({ rootMargin: '600px 0px' });
    });

    it('sets the file with the poster where the browser’s own controls start it', () => {
        player({ controls: true });

        screen.near();

        expect(video.getAttribute('src')).toBe('/media/v.mp4');
        expect(video.preload).not.toBe('auto');
    });

    it('prepares at once in a browser that cannot tell what is near the screen', () => {
        vi.stubGlobal('IntersectionObserver', undefined);
        delete window.IntersectionObserver;

        player({ controls: true });

        expect(video.getAttribute('poster')).toBe('/media/v.jpg');
        expect(video.getAttribute('src')).toBe('/media/v.mp4');
    });

    describe('set to start by itself', () => {
        it('buffers ahead as it comes near', () => {
            player({ autoplay: true });

            screen.near();

            expect(video.preload).toBe('auto');
            expect(video.getAttribute('src')).toBe('/media/v.mp4');
        });

        it('plays muted while most of it is on screen', () => {
            const made = player({ autoplay: true });

            screen.seen(0.7);

            expect(video.play).toHaveBeenCalled();
            expect(video.muted).toBe(true);
            expect(made.starts).toBe(true);
        });

        it('does not start while less than most of it is on screen', () => {
            player({ autoplay: true });

            screen.seen(0.3);

            expect(video.play).not.toHaveBeenCalled();
        });

        it('waits to be asked under reduced motion', () => {
            reducedMotion(true);
            const made = player({ autoplay: true });

            screen.near();
            screen.seen(1);

            expect(made.starts).toBe(false);
            expect(video.play).not.toHaveBeenCalled();
            expect(video.getAttribute('src')).toBeNull();
        });

        it('comes back muted after the visitor gave it sound and scrolled away', async () => {
            player({ autoplay: true });
            screen.seen(1);
            video.muted = false;

            screen.seen(0);
            screen.seen(1);

            expect(video.muted).toBe(true);
        });
    });

    it('never plays out of sight', async () => {
        player();
        await video.play();

        screen.seen(0);

        expect(video.pause).toHaveBeenCalled();
    });

    it('waits to be asked when not set to start by itself', () => {
        player();

        screen.seen(1);

        expect(video.play).not.toHaveBeenCalled();
    });

    it('plays from its button, loading its file then, and pauses on a second press', async () => {
        const made = player();

        made.toggle();
        expect(video.getAttribute('src')).toBe('/media/v.mp4');
        expect(video.play).toHaveBeenCalled();
        await Promise.resolve();
        expect(made.playing).toBe(true);

        made.toggle();
        expect(video.pause).toHaveBeenCalled();
        expect(made.playing).toBe(false);
    });

    it('moves a keyboard user’s focus from the play button, which hides, to the video', () => {
        const made = player();
        const button = html('<button>Play</button>');
        button.focus();

        made.playFrom(button);

        expect(document.activeElement).toBe(video);
    });

    it('leaves the focus alone when the button was pressed with a pointer', () => {
        const made = player();
        const button = html('<button>Play</button>');

        made.playFrom(button);

        expect(document.activeElement).toBe(document.body);
    });

    it('stops the others as it starts: one plays at a time', async () => {
        const made = player();
        const playing = vi.fn();
        window.addEventListener('rg-video-playing', (event) => playing(event.detail));

        await video.play();

        expect(playing).toHaveBeenCalledWith(made.$root);
    });

    it('stays quiet when another started with it and paused it first', () => {
        player();
        const playing = vi.fn();
        window.addEventListener('rg-video-playing', playing);

        video.dispatchEvent(new Event('play'));

        expect(playing).not.toHaveBeenCalled();
    });

    it('gives sound when asked, playing a paused video, and takes the others’ away', () => {
        const made = player();
        const sound = vi.fn();
        window.addEventListener('rg-video-sound', (event) => sound(event.detail));

        made.toggleSound();
        video.dispatchEvent(new Event('volumechange'));

        expect(video.muted).toBe(false);
        expect(made.muted).toBe(false);
        expect(video.play).toHaveBeenCalled();
        expect(sound).toHaveBeenCalledWith(made.$root);
    });

    it('says nothing to the others when its sound goes off', () => {
        const made = player();
        video.muted = false;
        made.muted = false;
        const sound = vi.fn();
        window.addEventListener('rg-video-sound', sound);

        made.quiet();
        video.dispatchEvent(new Event('volumechange'));

        expect(video.muted).toBe(true);
        expect(made.muted).toBe(true);
        expect(sound).not.toHaveBeenCalled();
    });

    it('is paused when its viewer closes, and lets its watchers go with it', () => {
        const made = player();

        made.pause();
        made.destroy();

        expect(video.pause).toHaveBeenCalled();
        expect(screen.loader().disconnect).toHaveBeenCalled();
        expect(screen.player().disconnect).toHaveBeenCalled();
    });

    it('keeps a poster the page drew it with', () => {
        video.setAttribute('poster', '/media/eager.jpg');
        const made = player();

        made.load();

        expect(video.getAttribute('poster')).toBe('/media/eager.jpg');
    });

    it('sets its file once', () => {
        const made = player();
        made.load();
        video.setAttribute('src', '/media/other.mp4');

        made.load();

        expect(video.getAttribute('src')).toBe('/media/other.mp4');
    });
});
