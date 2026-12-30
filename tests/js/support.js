// What the tests of the site's scripts share: every helper used by more than one test file lives here, so that two
// files never mean two things by the same words. tests/js/setup.js puts the page back as it was after each test.
import { vi } from 'vitest';

// The scripts set themselves up as they are imported: listeners on the page, state of their own. Each test that needs
// that afresh imports the module anew, after the listeners of the test before are gone (setup.js).
export async function load(name) {
    vi.resetModules();

    return loaded(name);
}

// A module as the scripts loaded since have it — the one they imported, not one of its own — to compare what they
// registered with what it exports.
export function loaded(name) {
    // Vite follows a path made of variables one folder deep: the admin's folders are named here.
    if (name.startsWith('admin/pages/')) {
        return import(`../../resources/js/admin/pages/${name.slice('admin/pages/'.length)}.js`);
    }

    if (name.startsWith('admin/')) {
        return import(`../../resources/js/admin/${name.slice('admin/'.length)}.js`);
    }

    return import(`../../resources/js/${name}.js`);
}

// Every listener added during a test, so that the next one starts on a page nobody listens to — jsdom keeps one page
// for a whole test file — and so that a test can hand a listener an event jsdom cannot make: one the browser itself
// made (isTrusted), say.
const added = [];
const nativeAdd = window.EventTarget.prototype.addEventListener;
const nativeRemove = window.EventTarget.prototype.removeEventListener;

// The test's `window` is Node's global standing in for jsdom's, with jsdom's functions bound to it as they were when
// the test began: its listeners go to jsdom's own window.
const jsdomWindow = window.jsdom.window;
const actual = (target) => (target === window ? jsdomWindow : target);

function listen(target, type, listener, options) {
    added.push({ target, type, listener, options });

    return nativeAdd.call(actual(target), type, listener, options);
}

function unlisten(target, type, listener, options) {
    const index = added.findIndex((one) => one.target === target && one.type === type && one.listener === listener);

    if (index !== -1) {
        added.splice(index, 1);
    }

    return nativeRemove.call(actual(target), type, listener, options);
}

window.EventTarget.prototype.addEventListener = function (type, listener, options) {
    return listen(this, type, listener, options);
};

window.EventTarget.prototype.removeEventListener = function (type, listener, options) {
    return unlisten(this, type, listener, options);
};

window.addEventListener = (type, listener, options) => listen(window, type, listener, options);
window.removeEventListener = (type, listener, options) => unlisten(window, type, listener, options);

export function removeListeners() {
    for (const { target, type, listener, options } of added.splice(0)) {
        nativeRemove.call(actual(target), type, listener, options);
    }
}

// Every MutationObserver made during a test, for the same reason: one a test left watching the page would answer
// for what the next test does there.
const NativeMutationObserver = window.MutationObserver;
const observing = new Set();

window.MutationObserver = class extends NativeMutationObserver {
    constructor(callback) {
        super(callback);
        observing.add(this);
    }
};

export function disconnectObservers() {
    observing.forEach((observer) => observer.disconnect());
    observing.clear();
}

// Calls the listeners of `type` on `target` with `event` as it is given: a plain object stands for what jsdom cannot
// dispatch. A listener added with { once: true } is let go as the browser would.
export function fire(target, type, event = {}) {
    for (const one of added.filter((listener) => listener.target === target && listener.type === type)) {
        if (one.options?.once) {
            target.removeEventListener(type, one.listener, one.options);
        }

        typeof one.listener === 'function' ? one.listener.call(target, event) : one.listener.handleEvent(event);
    }
}

// Properties jsdom fixes that a browser varies — the document's visibility, a page still prerendering, the browser's
// own features — set on the object itself for one test.
const overridden = [];

export function override(object, property, value) {
    overridden.push({ object, property, own: Object.getOwnPropertyDescriptor(object, property) });
    Object.defineProperty(object, property, { configurable: true, writable: true, value });
}

export function overrideGetter(object, property, get) {
    overridden.push({ object, property, own: Object.getOwnPropertyDescriptor(object, property) });
    Object.defineProperty(object, property, { configurable: true, get });
}

export function restoreOverrides() {
    for (const { object, property, own } of overridden.splice(0).reverse()) {
        if (own) {
            Object.defineProperty(object, property, own);
        } else {
            delete object[property];
        }
    }
}

let visibility = 'visible';

// The page on screen or not; `tell` dispatches visibilitychange, as the browser does when it changes.
export function setVisibility(state, { tell = true } = {}) {
    if (! Object.prototype.hasOwnProperty.call(document, 'visibilityState')) {
        overrideGetter(document, 'visibilityState', () => visibility);
        overrideGetter(document, 'hidden', () => visibility === 'hidden');
    }

    visibility = state;

    if (tell) {
        document.dispatchEvent(new Event('visibilitychange'));
    }
}

export function resetVisibility() {
    visibility = 'visible';
}

// ResizeObserver, which jsdom lacks: each one made, with what it watches; `resize` tells those watching an element
// that its size changed, as the browser does after laying the page out, with the size the element measures.
export function stubResizeObserver() {
    const observers = [];

    vi.stubGlobal('ResizeObserver', class {
        constructor(callback) {
            this.callback = callback;
            this.observed = [];
            observers.push(this);
        }

        observe(element) {
            this.observed.push(element);
        }

        unobserve(element) {
            this.observed = this.observed.filter((observed) => observed !== element);
        }

        disconnect() {
            this.observed = [];
        }
    });

    return {
        observers,
        resize: (element) => observers
            .filter((observer) => observer.observed.includes(element))
            .forEach((observer) => observer.callback([{ target: element, contentRect: element.getBoundingClientRect() }])),
    };
}

// jsdom lays nothing out, so nothing is on screen: this element is, with the size given.
export function onScreen(element, { width = 100, height = 20 } = {}) {
    element.getClientRects = () => [{ width, height }];

    return element;
}

// Where an element is on screen, as getBoundingClientRect says it: every side not given is 0, as jsdom has them all.
export const box = (rect) => () => ({ top: 0, bottom: 0, left: 0, right: 0, width: 0, height: 0, ...rect });

// The sizes jsdom leaves at 0 — offsetHeight, offsetWidth, clientWidth… — or an offsetParent it has none of, as given;
// a script may still set one, as it sets scrollTop.
export function sized(element, sizes) {
    for (const [name, value] of Object.entries(sizes)) {
        Object.defineProperty(element, name, { configurable: true, writable: true, value });
    }

    return element;
}

// ResizeObserver, which jsdom lacks: every one made, with what it observes, for the test to tell of a resize.
export function stubResizeObserver() {
    const observers = [];

    vi.stubGlobal('ResizeObserver', class {
        constructor(callback) {
            this.callback = callback;
            this.observed = [];
            this.disconnect = vi.fn();
            observers.push(this);
        }

        observe(element) {
            this.observed.push(element);
        }

        unobserve(element) {
            this.observed = this.observed.filter((observed) => observed !== element);
        }
    });

    return observers;
}

export function html(markup, into = document.body) {
    into.insertAdjacentHTML('beforeend', markup);

    return into.lastElementChild;
}

export function meta(name, content) {
    return html(`<meta name="${name}" content='${content}'>`, document.head);
}

// Lets the promises already settled run their callbacks: a script's await chain, several steps deep.
export async function settle(rounds = 20) {
    for (let index = 0; index < rounds; index++) {
        await Promise.resolve();
    }
}

export function jsonResponse(body, { status = 200 } = {}) {
    return new Response(body === undefined ? '' : JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

// A request still on its way: the promise it answers with, settled when the test says.
export function later() {
    let resolve;
    let reject;
    const promise = new Promise((done, fail) => {
        resolve = done;
        reject = fail;
    });

    return { promise, resolve, reject };
}

// A fetch that answers each call with the next answer given, the last one again once they run out: a Response, a
// function of the request, or an Error to fail with.
export function stubFetch(...answers) {
    const fetch = vi.fn(async (url, init) => {
        const answer = answers.length > 1 ? answers.shift() : answers[0];
        const value = typeof answer === 'function' ? await answer(url, init) : answer;

        if (value instanceof Error) {
            throw value;
        }

        return value instanceof Response ? value : jsonResponse(value ?? {});
    });

    vi.stubGlobal('fetch', fetch);

    return fetch;
}

// Two phones as their browsers name themselves.
export const IPHONE_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
export const ANDROID_AGENT = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';

// The bytes the browser keeps of a key, and a subscription made with the key of those bytes.
export const keyBuffer = (bytes) => new Uint8Array(bytes).buffer;

export const subscriptionWith = (bytes = [1, 2, 3]) => ({
    toJSON: () => ({ endpoint: 'https://push.example/1', keys: { auth: 'auth-1', p256dh: 'p-1' } }),
    options: { applicationServerKey: keyBuffer(bytes) },
    unsubscribe: vi.fn(async () => true),
});

// A browser that can get notifications, with the answer to its own question, the subscription it has and the
// service worker that keeps it.
export function pushBrowser({ permission = 'granted', answer = 'granted', subscription = null, agent = ANDROID_AGENT, standalone = false, touch = 0 } = {}) {
    const pushManager = { getSubscription: vi.fn(async () => subscription), subscribe: vi.fn(async () => subscriptionWith()) };
    const worker = { pushManager };
    const serviceWorker = {
        register: vi.fn(async () => worker),
        ready: Promise.resolve(worker),
        getRegistration: vi.fn(async () => worker),
        controller: { postMessage: vi.fn() },
    };
    const notification = { permission, requestPermission: vi.fn(async () => (notification.permission = answer)) };

    override(navigator, 'serviceWorker', serviceWorker);
    override(navigator, 'userAgent', agent);
    override(navigator, 'platform', agent === IPHONE_AGENT ? 'iPhone' : 'Linux');
    override(navigator, 'maxTouchPoints', touch);
    vi.stubGlobal('PushManager', class {});
    vi.stubGlobal('Notification', notification);
    vi.stubGlobal('matchMedia', (query) => ({ matches: query === '(display-mode: standalone)' && standalone }));

    return { serviceWorker, pushManager, notification };
}

// What a request sent as a form carried, by name.
export function formOf(init) {
    return Object.fromEntries(new URLSearchParams(init.body));
}

// An Alpine component as the page would have it: its data with the magics the methods read ($root, $dispatch, …).
// $nextTick runs its callback at once.
export function component(data, magics = {}) {
    return Object.assign(data, {
        $root: document.body,
        $el: document.body,
        $refs: {},
        $dispatch: vi.fn(),
        $nextTick: (callback) => callback(),
        ...magics,
    });
}

// $watch as a component is given it: what each property is watched with, called when the test says the property
// changed — Alpine calls it on the next tick of a change, which a test makes when it means to.
export function watcher() {
    const watching = {};

    return {
        $watch: (name, callback) => {
            (watching[name] ??= []).push(callback);
        },
        changed: (name, value) => (watching[name] ?? []).forEach((callback) => callback(value)),
        watched: () => Object.keys(watching),
    };
}

// What a component's methods get as `this` from Alpine: its own data merged with the data of every x-data around it,
// innermost first, as Alpine merges them. A property is read from the first that has it; one set goes to the first
// that has it — or, when none does, to the outermost, which every component inside it shares.
export function alpineScope(...stack) {
    const holds = (data, name) => {
        for (let object = data; object !== null && object !== Object.prototype; object = Object.getPrototypeOf(object)) {
            if (Object.prototype.hasOwnProperty.call(object, name)) {
                return true;
            }
        }

        return false;
    };

    const scope = new Proxy({}, {
        has: (_, name) => stack.some((data) => Reflect.has(data, name)),
        get: (_, name) => {
            const data = stack.find((one) => Reflect.has(one, name));

            return data === undefined ? undefined : Reflect.get(data, name, scope);
        },
        set: (_, name, value) => {
            const data = stack.find((one) => holds(one, name)) ?? stack.at(-1);
            const own = Object.getOwnPropertyDescriptor(data, name);

            if (own?.get && own?.set) {
                own.set.call(scope, value);

                return true;
            }

            return Reflect.set(data, name, value);
        },
    });

    return scope;
}

// The admin's toasts a component raised through its $dispatch (rg-admin-toast), each as its event's detail.
export const toastsOf = (dispatch) => dispatch.mock.calls.filter(([name]) => name === 'rg-admin-toast').map(([, detail]) => detail);

// window.Alpine as the scripts use it: Alpine.data registers a component's factory, Alpine.$data reads an element's
// data, as given with `bind`; Alpine.store makes a store, or reads one, and Alpine.directive registers a directive's
// handler, drawn during a clone as at any other time.
export function stubAlpine() {
    const factories = {};
    const data = new WeakMap();
    const stores = {};
    const directives = {};

    window.Alpine = {
        data: (name, factory) => {
            factories[name] = factory;
        },
        store: (name, value) => {
            if (value === undefined) {
                return stores[name];
            }

            stores[name] = value;
        },
        directive: (name, handler) => {
            directives[name] = handler;
        },
        skipDuringClone: (handler) => handler,
        $data: (element) => {
            for (let node = element; node; node = node.parentElement) {
                if (data.has(node)) {
                    return data.get(node);
                }
            }

            return undefined;
        },
    };

    return {
        factories,
        stores,
        directives,
        bind: (element, value) => {
            data.set(element, value);

            return value;
        },
        make: (name, args, magics) => component(factories[name](args), magics),
    };
}

// Navigations jsdom does not make — a reload, a page of another address — reported as it refuses them; a change of
// the fragment alone it makes, and location.hash says where to.
export function recordNavigations() {
    const navigations = [];
    const heard = (error) => {
        if (/navigation/i.test(error.message)) {
            navigations.push(error.message);
        }
    };

    window.jsdom.virtualConsole.on('jsdomError', heard);
    onCleanup(() => window.jsdom.virtualConsole.off('jsdomError', heard));

    return navigations;
}

const cleanups = [];

export function onCleanup(callback) {
    cleanups.push(callback);
}

export function runCleanups() {
    for (const callback of cleanups.splice(0).reverse()) {
        callback();
    }
}
