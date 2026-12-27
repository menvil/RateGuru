// Tells the traffic tracker that a page ran in a real browser: the arrival
// token the server printed goes back once, after a prerendered page is
// actually shown — and again for each page a wire:navigate move brings in
// (a profile, a category, a tag), whose head carries its own token. Each
// token goes back once, however often its page is shown. A game page sends
// it through its own first call instead. A sign-up dialog calls
// rgTrafficSignal('signup_form') when it opens — with { post: id } on a
// post's page (resources/js/auth-modal.js) — and a page that shows a
// sign-in or sign-up form names that signal on an element of its own
// (data-rg-traffic-signal), sent once as the page is in; a post's share buttons call
// rgTrafficSignal('post_shared', { post: id }) for a share that never passes
// the server — by email, a copied link or the system's share sheet. Those
// wait until the page's own token is back, since the visit they go on may
// be the one it makes, and until a prerendered page is shown.
var rgTrafficOpening = Promise.resolve();

function rgTrafficSend(signal, arrival, fields) {
    var csrf = document.querySelector('meta[name="csrf-token"]');
    var body = new URLSearchParams({ signal: signal });

    if (arrival) {
        body.set('arrival', arrival);
    }

    Object.keys(fields || {}).forEach(function (name) {
        body.set(name, String(fields[name]));
    });

    try {
        return fetch('/visit/signal', {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: { 'X-CSRF-TOKEN': csrf ? csrf.content : '', 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body: body.toString(),
        }).catch(function () {});
    } catch (e) {
        return Promise.resolve();
    }
}

// The signals of a page go one after another, each once the one before has its answer, so the tracker reads them in
// the order they happened: the first thing that opened the sign-in dialog stays the first, whatever the network does.
var rgTrafficSignals = Promise.resolve();

window.rgTrafficSignal = function (signal, fields) {
    var send = function () {
        rgTrafficSignals = rgTrafficSignals
            .then(function () {
                return rgTrafficOpening;
            })
            .then(function () {
                return rgTrafficSend(signal, null, fields);
            })
            .catch(function () {});
    };

    if (document.prerendering) {
        document.addEventListener('prerenderingchange', send, { once: true });
    } else {
        send();
    }
};

var rgTrafficSentArrivals = {};

function rgTrafficOpened() {
    var meta = document.querySelector('meta[name="rg-arrival"]');

    if (document.prerendering || !meta || !meta.content || meta.dataset.sent || rgTrafficSentArrivals[meta.content]) {
        return;
    }

    meta.dataset.sent = '1';
    rgTrafficSentArrivals[meta.content] = true;
    rgTrafficOpening = rgTrafficSend('opened', meta.content);
}

function rgTrafficPageSignals() {
    document.querySelectorAll('[data-rg-traffic-signal]:not([data-sent])').forEach(function (element) {
        element.dataset.sent = '1';

        // A standalone sign-in or sign-up page names the state it shows and itself as what showed it.
        const fields = element.dataset.rgTrafficTrigger
            ? { mode: element.dataset.rgTrafficMode, trigger: element.dataset.rgTrafficTrigger }
            : undefined;

        window.rgTrafficSignal(element.dataset.rgTrafficSignal, fields);
    });
}

function rgTrafficPageIn() {
    rgTrafficOpened();
    rgTrafficPageSignals();
}

if (document.prerendering) {
    document.addEventListener('prerenderingchange', rgTrafficPageIn, { once: true });
} else if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', rgTrafficPageIn, { once: true });
} else {
    rgTrafficPageIn();
}

// Livewire fires it once a page is in, the first one included: a page a
// move brought in has replaced the head, and with it the token.
document.addEventListener('livewire:navigated', rgTrafficPageIn);

// What an arriving page's visitor sees and does, while Traffic sources records
// it (the server prints <meta name="rg-presence"> on such a page): whether the
// page was on screen when it began and how long until it was — a popunder
// loads behind the window — how long the window's first page took to load,
// how long it stayed on screen, the first touch,
// click, key or wheel the browser itself made (isTrusted) and how long after
// the page was first on screen, inputs a script made instead, and input while
// hidden; and, once, a few facts of the browser a server compares with what it
// says it is: its time zone, languages and system, its screen and window, its
// touch points, cores and memory, whether WebDriver or another automation
// tool drives it (BotD, loaded only here and told not to call home), whether
// the page is inside another site's frame, and whether its graphics are drawn
// by software — a class, never the renderer's name; and how fast the page came
// and answered input (rgSpeedFields). No address, no canvas or
// audio print, nothing stored in the browser. It reports 3 seconds after the
// page is first on screen, half a second after the first input, after 15
// seconds whatever happened, and when the page is hidden or left — only when
// something changed, and past four reports only for something seen first
// (the page on screen, its load, the first input, BotD's verdict), eight at
// most but for the one that first carries the load time. A
// timer reports only while the page is on screen, but for the one at 15
// seconds. A page a wire:navigate move brings in is measured on its own, with
// a count and a clock of its own, once the page it replaced has reported what
// it had; what happens on it is never put on the page before.
var rgPresence = null;
// BotD judges the browser, not the page: loaded once a window, its verdict goes with each page measured after it.
var rgPresenceBotd = null;
var rgPresenceBotdLoading = false;
var rgPresenceListening = false;
var rgPresenceLoaded = false;

function rgPresenceGraphics() {
    try {
        var canvas = document.createElement('canvas');
        var gl = canvas.getContext('webgl') || canvas.getContext('experimental-webgl');

        if (!gl) {
            return 'none';
        }

        var info = gl.getExtension('WEBGL_debug_renderer_info');
        var renderer = String(info ? gl.getParameter(info.UNMASKED_RENDERER_WEBGL) : gl.getParameter(gl.RENDERER));
        var lose = gl.getExtension('WEBGL_lose_context');

        if (lose) {
            lose.loseContext();
        }

        return /swiftshader|llvmpipe|softpipe|software|basic render/i.test(renderer) ? 'software' : 'hw';
    } catch (e) {
        return 'none';
    }
}

function rgPresenceAutomation() {
    var marks = 0;

    try {
        marks |= window._phantom || window.callPhantom ? 1 : 0;
        marks |= window.__nightmare ? 2 : 0;
        marks |= window.domAutomation || window.domAutomationController ? 4 : 0;
        marks |= window.Cypress ? 8 : 0;
        marks |= Object.keys(window).some(function (key) { return /^(__playwright|__pw|\$?cdc_)/.test(key); }) ? 16 : 0;
        marks |= document.documentElement.getAttribute('webdriver') !== null ? 32 : 0;
    } catch (e) {}

    return marks;
}

function rgPresenceBrowser() {
    var framed = false;

    try {
        framed = window.top !== window.self;
    } catch (e) {
        framed = true;
    }

    var zone = '';

    try {
        zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
    } catch (e) {}

    return {
        wd: navigator.webdriver ? 1 : 0,
        auto: rgPresenceAutomation(),
        frm: framed ? 1 : 0,
        gl: rgPresenceGraphics(),
        tz: zone,
        tzo: new Date().getTimezoneOffset(),
        langs: (navigator.languages || [navigator.language || '']).slice(0, 2).join(','),
        plat: navigator.platform || '',
        sw: screen.width,
        sh: screen.height,
        ww: window.innerWidth,
        wh: window.innerHeight,
        ow: window.outerWidth,
        oh: window.outerHeight,
        dpr: window.devicePixelRatio || 1,
        mtp: navigator.maxTouchPoints || 0,
        hc: navigator.hardwareConcurrency || '',
        dm: navigator.deviceMemory || '',
        plg: navigator.plugins ? navigator.plugins.length : '',
    };
}

function rgPresenceFields(state) {
    var now = performance.now();
    var visible = state.visibleMs + (state.visibleSince === null ? 0 : now - state.visibleSince);
    var fields = Object.assign({}, state.browser, {
        vis0: state.vis0 ? 1 : 0,
        tvis: state.firstVisible === null ? '' : Math.max(0, Math.round(state.firstVisible - state.start)),
        tload: rgPresenceLoadMs(state),
        visms: Math.round(visible),
        tin: state.firstInput === null || state.firstVisible === null ? '' : Math.max(0, Math.round(state.firstInput - state.firstVisible)),
        inkind: state.inputKind || '',
        ins: state.inputs,
        unt: state.untrusted,
        hin: state.hiddenInput ? 1 : 0,
        botd: state.botd || '',
    }, rgSpeedFields(state));

    Object.keys(fields).forEach(function (name) {
        if (fields[name] === '' || fields[name] === null || fields[name] === undefined) {
            delete fields[name];
        }
    });

    return fields;
}

function rgPresenceReport(state, leaving) {
    state.browser = state.browser || rgPresenceBrowser();
    var fields = rgPresenceFields(state);
    // Visible time alone moves on by itself: a report only for something new, rounded so a page left on screen isn't one.
    var key = JSON.stringify(Object.assign({}, fields, { visms: Math.floor((fields.visms || 0) / 10000) }));
    // What a report must carry whatever went before: the page first on screen, its load, the first input, BotD's verdict,
    // the largest paint, and a slower response to input than the last one sent.
    var firsts = [fields.tvis !== undefined, fields.tload !== undefined, fields.tin !== undefined || fields.ins > 0, fields.botd !== undefined, fields.lcp !== undefined, fields.inp || 0].join();

    // The first page's load time goes out once whatever the cap: a slow page can use its eight reports before it loads.
    var loadFirst = fields.tload !== undefined && !state.loadSent;

    if (key === state.lastKey || (state.reports >= 4 && firsts === state.lastFirsts) || (state.reports >= 8 && !loadFirst)) {
        return;
    }

    state.lastKey = key;
    state.lastFirsts = firsts;
    state.loadSent = state.loadSent || fields.tload !== undefined;
    state.reports++;

    if (leaving && navigator.sendBeacon) {
        var csrf = document.querySelector('meta[name="csrf-token"]');
        var body = new URLSearchParams(Object.assign({ signal: 'presence', _token: csrf ? csrf.content : '' }, state.arrival ? { arrival: state.arrival } : {}, fields));

        try {
            // A beacon the browser would not queue — too large, or too many queued — goes the ordinary way below.
            if (navigator.sendBeacon('/visit/signal', body)) {
                return;
            }
        } catch (e) {}
    }

    rgTrafficSignals = rgTrafficSignals
        .then(function () {
            return rgTrafficOpening;
        })
        .then(function () {
            return rgTrafficSend('presence', state.arrival, fields);
        })
        .catch(function () {});
}

// A timer reports only for the page it was set on, and only while that page is on screen — but the one at 15 seconds:
// a hidden page reports when it is hidden or left.
function rgPresenceLater(state, delay, always) {
    window.setTimeout(function () {
        if (state === rgPresence && (always || document.visibilityState === 'visible')) {
            rgPresenceReport(state, false);
        }
    }, delay);
}

// The page being measured: its own token, or — on a game page, whose player took the token — its address.
function rgPresencePage() {
    var arrival = document.querySelector('meta[name="rg-arrival"]');

    return arrival && arrival.content ? arrival.content : location.href;
}

// Once a window: each listener works on the page measured now, never on one a move replaced.
function rgPresenceListen() {
    if (rgPresenceListening) {
        return;
    }

    rgPresenceListening = true;

    document.addEventListener('visibilitychange', function () {
        var state = rgPresence;
        var now = performance.now();

        if (!state) {
            return;
        }

        if (document.visibilityState === 'visible') {
            if (state.firstVisible === null) {
                state.firstVisible = now;
                rgPresenceLater(state, 3000);
            }

            state.visibleSince = now;
        } else {
            if (state.visibleSince !== null) {
                state.visibleMs += now - state.visibleSince;
                state.visibleSince = null;
            }

            rgPresenceReport(state, true);
        }
    });

    var kinds = { pointerdown: 'pointer', touchstart: 'touch', keydown: 'key', wheel: 'wheel' };

    Object.keys(kinds).forEach(function (type) {
        window.addEventListener(type, function (event) {
            var state = rgPresence;

            if (!state) {
                return;
            }

            if (!event.isTrusted) {
                // A password manager types into fields with keys a script makes: only clicks, touches and wheels count.
                if (type === 'keydown') {
                    return;
                }

                state.untrusted = Math.min(state.untrusted + 1, 1000);

                return;
            }

            state.inputs = Math.min(state.inputs + 1, 1000);
            state.hiddenInput = state.hiddenInput || document.visibilityState !== 'visible';

            if (state.firstInput === null) {
                state.firstInput = performance.now();
                // A finger makes a pointerdown before its touchstart.
                state.inputKind = type === 'pointerdown' && event.pointerType === 'touch' ? 'touch' : kinds[type];
                rgPresenceLater(state, 500);
            }
        }, { capture: true, passive: true });
    });

    window.addEventListener('pagehide', function () {
        if (rgPresence) {
            rgPresenceReport(rgPresence, true);
        }
    });
}

function rgPresenceNavigation() {
    return performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] || null : null;
}

// When the window's first page was shown: its navigation began the clock, or — prerendered — its activation did.
function rgPresenceActivation() {
    var entry = rgPresenceNavigation();

    return entry && entry.activationStart ? entry.activationStart : 0;
}

// How long the window's first page took to load, from its start, once it has; a page a move brought in loads no document.
function rgPresenceLoadMs(state) {
    var entry = state.first ? rgPresenceNavigation() : null;

    return entry && entry.loadEventEnd > 0 ? Math.max(0, Math.round(entry.loadEventEnd - state.start)) : '';
}

// How fast the page came to its visitor, counted as Chrome counts it for PageSpeed. The window's first page only: the
// first byte, the first paint and the largest one — what it was, which host its file came from, when that file began
// and finished loading and, where the host lets the browser say (Timing-Allow-Origin), how long connecting and the
// host's answer took and whether the browser had the file already. Every page measured: its slowest response to a
// touch, click or key, on which element (its tag and the data-testid the site gave it, never its text), and the three
// parts of it — waiting for the page's other work, its handlers, drawing what they changed.
var rgSpeedLargest = null;
var rgSpeedObserving = false;

function rgSpeedObserve(type, options, each) {
    try {
        if (!window.PerformanceObserver || (PerformanceObserver.supportedEntryTypes || []).indexOf(type) === -1) {
            return;
        }

        new PerformanceObserver(function (list) {
            list.getEntries().forEach(each);
        }).observe(Object.assign({ type: type, buffered: true }, options || {}));
    } catch (e) {}
}

function rgSpeedTarget(element) {
    if (!element || !element.tagName) {
        return '';
    }

    var named = element.closest ? element.closest('[data-testid]') : null;

    return (element.tagName.toLowerCase() + (named ? ' ' + named.getAttribute('data-testid') : '')).slice(0, 64);
}

function rgSpeedInteraction(entry) {
    var state = rgPresence;

    // An input on the page before a move is that page's, which has reported what it had.
    if (!state || !entry.interactionId || entry.startTime < state.since || (state.slowest && state.slowest.ms >= entry.duration)) {
        return;
    }

    state.slowest = {
        ms: Math.round(entry.duration),
        wait: Math.max(0, Math.round(entry.processingStart - entry.startTime)),
        run: Math.max(0, Math.round(entry.processingEnd - entry.processingStart)),
        draw: Math.max(0, Math.round(entry.startTime + entry.duration - entry.processingEnd)),
        // Read now: what it was on may be gone from the page by the report.
        target: rgSpeedTarget(entry.target),
        kind: entry.name.indexOf('key') === 0 ? 'key' : 'pointer',
    };
}

// Once a window. The browser keeps what came before the script for these (buffered): the paints, a slow first input.
function rgSpeedListen() {
    if (rgSpeedObserving) {
        return;
    }

    rgSpeedObserving = true;
    rgSpeedObserve('largest-contentful-paint', null, function (entry) {
        rgSpeedLargest = entry;
    });
    // The slowest only: anything quicker than 40 ms would not be.
    rgSpeedObserve('event', { durationThreshold: 40 }, rgSpeedInteraction);
}

function rgSpeedFrom(url) {
    var meta = document.querySelector('meta[name="rg-presence"]');
    var host = '';

    try {
        host = new URL(url, location.href).host;
    } catch (e) {
        return 'other';
    }

    var hostOf = function (address) {
        try {
            return address ? new URL(address).host : null;
        } catch (e) {
            return null;
        }
    };

    if (host === location.host) {
        return 'site';
    }

    if (meta && host === hostOf(meta.getAttribute('data-media'))) {
        return 'media';
    }

    return meta && host === hostOf(meta.getAttribute('data-static')) ? 'static' : 'other';
}

function rgSpeedFields(state) {
    var since = function (time) {
        return Math.max(0, Math.round(time - state.start));
    };
    var fields = {};
    var slowest = state.slowest;

    if (slowest) {
        Object.assign(fields, { inp: slowest.ms, inpwait: slowest.wait, inprun: slowest.run, inpdraw: slowest.draw, inpel: slowest.target, inpkind: slowest.kind });
    }

    if (!state.first) {
        return fields;
    }

    var navigation = rgPresenceNavigation();
    var paint = performance.getEntriesByName ? performance.getEntriesByName('first-contentful-paint')[0] : null;
    var largest = rgSpeedLargest;

    if (navigation && navigation.responseStart > 0) {
        fields.ttfb = since(navigation.responseStart);
    }

    if (paint) {
        fields.fcp = since(paint.startTime);
    }

    if (!largest) {
        return fields;
    }

    var tag = largest.element ? largest.element.tagName.toLowerCase() : '';

    fields.lcp = since(largest.startTime);
    fields.lcpel = tag === 'img' || tag === 'image' ? 'image' : (tag === 'video' ? 'video' : (largest.url ? 'background' : 'text'));

    var file = largest.url ? performance.getEntriesByName(largest.url, 'resource')[0] : null;

    if (largest.url) {
        fields.lcpfrom = rgSpeedFrom(largest.url);
    }

    if (file) {
        fields.lcps = since(file.startTime);
        fields.lcpe = since(file.responseEnd);

        // Zero but for a host that lets the browser say.
        if (file.responseStart > 0) {
            fields.lcpconn = Math.max(0, Math.round(file.connectEnd - file.domainLookupStart));
            fields.lcpwait = Math.max(0, Math.round(file.responseStart - file.requestStart));
            fields.lcpcache = file.transferSize === 0 && file.decodedBodySize > 0 ? 'browser' : 'network';
        }
    }

    return fields;
}

function rgPresenceStart() {
    if (document.prerendering) {
        return;
    }

    // Times on the page count from its own start: a page a move brought in starts now, on the window's clock.
    var first = !rgPresenceLoaded;
    var start = first ? rgPresenceActivation() : performance.now();
    rgPresenceLoaded = true;

    var measured = !!document.querySelector('meta[name="rg-presence"]');
    var page = rgPresencePage();

    // The page measured already: Livewire's event for the first page comes beside the page's own.
    if (rgPresence && measured && rgPresence.page === page) {
        return;
    }

    // A page a move replaced reports what it had and is done; its timers find it is no longer the page measured.
    if (rgPresence) {
        rgPresenceReport(rgPresence, false);
        rgPresence = null;
    }

    if (!measured) {
        return;
    }

    rgPresenceListen();
    rgSpeedListen();

    var arrival = document.querySelector('meta[name="rg-arrival"]');
    var visible = document.visibilityState === 'visible';
    var state = rgPresence = {
        page: page,
        first: first,
        start: start,
        // Input on screen from here on is this page's.
        since: first ? 0 : performance.now(),
        slowest: null,
        arrival: arrival ? arrival.content : null,
        vis0: visible,
        firstVisible: visible ? performance.now() : null,
        visibleSince: visible ? performance.now() : null,
        visibleMs: 0,
        firstInput: null,
        inputKind: null,
        inputs: 0,
        untrusted: 0,
        hiddenInput: false,
        botd: rgPresenceBotd,
        browser: null,
        reports: 0,
        loadSent: false,
        lastKey: '',
        lastFirsts: '',
    };

    if (visible) {
        rgPresenceLater(state, 3000);
    }

    rgPresenceLater(state, 15000, true);

    if (rgPresenceBotdLoading) {
        return;
    }

    rgPresenceBotdLoading = true;

    // BotD in a chunk of its own, after the page is in; its verdict rides along with the next report of the page measured then.
    window.setTimeout(function () {
        import('@fingerprintjs/botd')
            .then(function (botd) {
                return botd.load({ monitoring: false });
            })
            .then(function (detector) {
                var result = detector.detect();
                rgPresenceBotd = result.bot ? String(result.botKind || 'unknown') : 'none';

                if (rgPresence) {
                    rgPresence.botd = rgPresenceBotd;
                }
            })
            .catch(function () {});
    }, 0);
}

if (document.prerendering) {
    document.addEventListener('prerenderingchange', rgPresenceStart, { once: true });
} else if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', rgPresenceStart, { once: true });
} else {
    rgPresenceStart();
}

// A page a wire:navigate move brought in: the page before reports what it had, and this one is measured on its own.
document.addEventListener('livewire:navigated', rgPresenceStart);
