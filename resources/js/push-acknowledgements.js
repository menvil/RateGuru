// What a browser keeps to remember that the site already took today's report of its push subscription (push.js,
// rg.push.seen) or of the installed app being opened (rg.app.opened). Turning the measurement switch changes what the
// site keeps of the browser, so a report taken before it is not trusted any more: both are forgotten on every page, by
// app.js, whether or not push.js was ever loaded there — a page with no notification offer loads it only for a browser
// with notifications on or running installed.
export const SEEN_KEY = 'rg.push.seen';
export const OPENED_KEY = 'rg.app.opened';

export function forgetAcknowledgements() {
    for (const key of [SEEN_KEY, OPENED_KEY]) {
        try {
            localStorage.removeItem(key);
        } catch {
            // Private browsing: nothing was remembered.
        }
    }
}
