// Run before every test file: each test starts on an empty page that nothing listens to, with nothing kept in the
// browser's storage and the real clock.
import { afterEach, beforeEach, vi } from 'vitest';
import { disconnectObservers, removeListeners, resetVisibility, restoreOverrides, runCleanups } from './support.js';

// jsdom draws nothing: a canvas has no context, and it says so on the console. The scripts check for one and go on.
HTMLCanvasElement.prototype.getContext = () => null;

beforeEach(() => {
    window.history.replaceState(null, '', '/');
});

afterEach(() => {
    runCleanups();
    removeListeners();
    disconnectObservers();
    restoreOverrides();
    resetVisibility();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();

    document.head.innerHTML = '';
    document.body.innerHTML = '';

    for (const attribute of [...document.documentElement.attributes]) {
        document.documentElement.removeAttribute(attribute.name);
    }

    localStorage.clear();
    sessionStorage.clear();

    // What the scripts hang on window for the pages, and what they read there: set again by the next import.
    for (const key of Object.keys(window)) {
        if (/^rg[A-Z]/.test(key)) {
            delete window[key];
        }
    }

    delete window.Alpine;
    delete window.Livewire;
});
