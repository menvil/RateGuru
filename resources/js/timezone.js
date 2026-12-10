// Tells the site a signed-in member's time zone, which Engagement counts their
// days in (docs/architecture/engagement.md, "Days"): the page's head carries
// the zone kept for them (rg-timezone, members only), and the browser's own
// goes back only when it differs — once while it is on its way, however many
// pages a wire:navigate move brings in, and again only if it was not taken or
// a page later carries another zone.
var rgTimezoneSent = null;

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

    // A page that carries the zone sent says it was taken: a later difference is sent again.
    if (kept.content === rgTimezoneSent) {
        rgTimezoneSent = null;
    }

    if (!zone || zone === kept.content || zone === rgTimezoneSent) {
        return;
    }

    rgTimezoneSent = zone;

    var csrf = document.querySelector('meta[name="csrf-token"]');

    try {
        fetch('/account/timezone', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrf ? csrf.content : '', 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body: new URLSearchParams({ timezone: zone }).toString(),
        }).then(function (response) {
            // Not taken: the next page may try again.
            if (!response.ok && rgTimezoneSent === zone) {
                rgTimezoneSent = null;
            }
        }).catch(function () {
            if (rgTimezoneSent === zone) {
                rgTimezoneSent = null;
            }
        });
    } catch (e) {
        // Never in the member's way.
        rgTimezoneSent = null;
    }
}

document.addEventListener('DOMContentLoaded', rgSendTimezone);
document.addEventListener('livewire:navigated', rgSendTimezone);
