// Tells the site a signed-in member's time zone, which Engagement counts their
// days in (docs/architecture/engagement.md, "Days"): the page's head carries
// the zone kept for them (rg-timezone, members only), and the browser's own
// goes back only when it differs — once while it is on its way, however many
// pages a wire:navigate move brings in, and again by a later page that still
// differs once that request is done.
// The zone on its way to the site, if one is: sent once while it is, and again by a later page that still differs —
// one carrying a zone another device set meanwhile included — once it is done, taken or not.
var rgTimezonePending = null;

function rgSendTimezone() {
    var kept = document.querySelector('meta[name="rg-timezone"]');

    if (!kept) {
        return;
    }

    var zone;

    try {
        zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    } catch (e) {
        return;
    }

    if (!zone || zone === kept.content || zone === rgTimezonePending) {
        return;
    }

    rgTimezonePending = zone;

    var done = function () {
        if (rgTimezonePending === zone) {
            rgTimezonePending = null;
        }
    };

    var csrf = document.querySelector('meta[name="csrf-token"]');

    try {
        fetch('/account/timezone', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrf ? csrf.content : '', 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body: new URLSearchParams({ timezone: zone }).toString(),
        }).then(done, done);
    } catch (e) {
        // Never in the member's way.
        done();
    }
}

document.addEventListener('DOMContentLoaded', rgSendTimezone);
document.addEventListener('livewire:navigated', rgSendTimezone);
