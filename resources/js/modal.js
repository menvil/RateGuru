// Lays a page-level dialog out in the room it really has.
//
// The app header is sticky and sits above page-level dialogs, so a tall one —
// the image viewer — used to slide its title row and close button under it.
// A dialog that opts in (`below-header` on <x-ui.modal>) is placed between the
// header's bottom edge and the bottom of the screen instead, and is told how
// much room that is, so its content can scale to fit and the gap above it
// equals the gap below it at every screen size.
//
// Everything is measured, never assumed: the header is taller on mobile while
// the search row is open, and a dialog inside a panel that moves (the post
// drawer) is positioned against that panel, not against the viewport.
window.rgPlaceModalBelowHeader = function (dialog) {
    const backdrop = dialog.querySelector('[data-testid="modal-backdrop"]');
    const panel = dialog.querySelector('[data-modal-panel]');

    if (! backdrop || ! panel) {
        return;
    }

    // The backdrop is `fixed inset-0`: exactly the box the dialog is positioned against.
    const frame = backdrop.getBoundingClientRect();

    if (frame.height === 0) {
        return;
    }

    const header = document.querySelector('[data-app-header]');
    const headerBottom = header ? header.getBoundingClientRect().bottom : 0;
    const top = Math.min(Math.max(0, headerBottom - frame.top), frame.height);

    // Everything of the dialog that is not its content: title row, body padding, borders.
    const body = panel.querySelector('[data-modal-body]');
    const bodyStyle = body ? window.getComputedStyle(body) : null;
    const chrome = body
        ? panel.offsetHeight - body.offsetHeight + parseFloat(bodyStyle.paddingTop) + parseFloat(bodyStyle.paddingBottom)
        : 0;

    dialog.style.setProperty('--rg-modal-top', `${top}px`);
    dialog.style.setProperty('--rg-modal-height', `${frame.height - top}px`);
    dialog.style.setProperty('--rg-modal-chrome', `${chrome}px`);
};

// A dialog that comes up from the bottom on a phone (`sheet-on-phones` on
// <x-ui.modal>) is pulled down to close: by its handle or its title row, never
// from a field or a button, and only while it is a sheet — the same media query
// the stylesheet makes it one by. Let go before it has moved 90 pixels, it goes
// back.
window.rgSheetSwipe = function (panel, close) {
    const sheet = window.matchMedia('(max-width: 639px), (max-height: 499px)');
    let start = null;
    let moved = 0;
    // The one finger or pointer pulling the sheet: a second one touching meanwhile moves nothing.
    let pointer = null;

    panel.addEventListener('pointerdown', (event) => {
        if (start !== null || ! sheet.matches || event.button !== 0 || ! event.target.closest('[data-modal-grab]') || event.target.closest('button, a, input, select, textarea')) {
            return;
        }

        start = event.clientY;
        moved = 0;
        pointer = event.pointerId;
        panel.style.transition = 'none';
        panel.setPointerCapture?.(event.pointerId);
    });

    panel.addEventListener('pointermove', (event) => {
        if (start === null || event.pointerId !== pointer) {
            return;
        }

        moved = Math.max(0, event.clientY - start);
        panel.style.transform = `translateY(${moved}px)`;
    });

    const release = (event, closing) => {
        if (start === null || event.pointerId !== pointer) {
            return;
        }

        start = null;
        pointer = null;
        panel.style.transition = '';
        panel.style.transform = '';

        if (closing && moved > 90) {
            close();
        }
    };

    panel.addEventListener('pointerup', (event) => release(event, true));
    // A pull the browser took over — a scroll, a system gesture — was never let go: the sheet goes back.
    panel.addEventListener('pointercancel', (event) => release(event, false));
};
