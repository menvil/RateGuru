// A form marked data-submit-once takes no second press while its first is on its way: the browser follows the answer to
// the last one, so a double click on "Email me a link" would show the answer to the second request and never the one
// that says the link was sent. The form is aria-busy meanwhile, and its button dimmed
// (resources/css/site/submit-once.css).
//
// A form this page's own scripts answer (preventDefault) keeps its own count of presses and is left alone — unless they
// come after this one and let the form go themselves, once they have the answer (password-link.js).
const FORM = 'form[data-submit-once]';

// The person may have stopped the page loading, or the network may have lost the request: the form works again by itself.
const LET_GO_MS = 10_000;

const timers = new WeakMap();

// The form, and the buttons that send it from elsewhere on the page: a press on one shows on that button.
const withButtons = (form) => [form, ...[...form.elements].filter((element) => ! form.contains(element))];

export const letGo = (form) => {
    // A page the browser kept goes on counting once it is back: the count of an earlier press must not end a later one's.
    window.clearTimeout(timers.get(form));
    withButtons(form).forEach((element) => element.removeAttribute('aria-busy'));
};

document.addEventListener('submit', (event) => {
    const form = event.target;

    if (event.defaultPrevented || ! form.matches(FORM)) {
        return;
    }

    if (form.getAttribute('aria-busy') === 'true') {
        event.preventDefault();

        return;
    }

    withButtons(form).forEach((element) => element.setAttribute('aria-busy', 'true'));
    timers.set(form, window.setTimeout(() => letGo(form), LET_GO_MS));
});

// Back to this page, kept as it was left, with the form still waiting: by the browser, or by Livewire (wire:navigate).
const letAllGo = () => document.querySelectorAll(FORM).forEach(letGo);

window.addEventListener('pageshow', (event) => event.persisted && letAllGo());
document.addEventListener('livewire:navigated', letAllGo);
