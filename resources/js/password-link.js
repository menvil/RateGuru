import { letGo } from './submit-once.js';

// The forms that email the link to choose a password from the sign-in dialog, and from a game's sign-up
// (data-password-link), are answered in place: the dialog goes on to the screen that says the link was sent
// (rgAuthModal.draw), and the page under it stays as the person left it — the feed scrolled where it was, a comment
// half written. The server draws that screen, the same one a whole page would show (PasswordResetLinkController).
//
// Whatever has no place in the dialog — an answer that never came, a session run out — goes the way the form goes
// without a script: posted by the browser, which shows what comes of it. A person who has moved on meanwhile is left
// where they are, whatever the answer.
const FORM = 'form[data-password-link]';

const TOO_MANY = 429;
const REFUSED = 422;

// The last request of each form: a form let go of before its answer came (submit-once.js) may be sent again, and the
// answer to the first is then no longer waited for.
const latest = new WeakMap();

// Where the person is as they press: on this visit to this screen of the dialog, or this step of the game, with this
// address. An answer is for them while they are there still. Nowhere, once the screen or the dialog is gone.
const placeOf = (dialog, form, pressed) => {
    const { open, visit } = window.Alpine.$data(dialog);
    const inDialog = dialog.contains(form);

    if (pressed.getClientRects().length === 0 || (inDialog && ! open)) {
        return null;
    }

    // The address stands on the sign-in screen the button is on, or in the form's own field.
    return JSON.stringify([inDialog ? visit : null, window.Alpine.$data(pressed).email ?? form.elements.email.value]);
};

// Where what the server refused is said: under the form's own field, or, for a button that sends the form from inside
// another one — the email step of the sign-in screen — under that one's field. The button of the password step stands
// under no field, and has nothing to say it in.
const refusalPlace = (form, button) => [form, button?.closest('form')].find((place) => place?.querySelector('template[data-refusal]')) ?? form;

// Says what the server refused there, drawn as the server would have drawn it.
const refuse = (form, button, status, answer) => {
    const place = refusalPlace(form, button);
    const template = place.querySelector('template[data-refusal]');
    const words = { [REFUSED]: answer?.errors?.email?.[0], [TOO_MANY]: template?.dataset.tooMany }[status];

    if (! template || ! words) {
        return false;
    }

    const refusal = template.content.firstElementChild.cloneNode(true);

    refusal.querySelector('li').textContent = words;
    template.before(refusal);

    const field = place.querySelector('input[type="email"]');

    // The address is what there is to put right: the words go once it is another than the one refused, its default value
    // as on a page that comes back with it (forgot-password-form.blade.php).
    if (field) {
        field.defaultValue = field.value;
        field.focus();
    }

    return true;
};

const sendWithThePage = (form, button) => {
    // form.submit() leaves out the button that was pressed, which says what the link is for. The form is as it was
    // afterwards: the browser may bring this very page back, and the next press may be another button's.
    const pressed = Object.assign(document.createElement('input'), { type: 'hidden', name: button?.name ?? '', value: button?.value ?? '' });

    form.append(pressed);
    form.submit();
    pressed.remove();
};

// Heard after submit-once.js, imported above: a second press on the same form is stopped there.
document.addEventListener('submit', async (event) => {
    const form = event.target;
    const dialog = document.querySelector('[data-auth-modal]');

    if (event.defaultPrevented || ! dialog || ! form.matches(FORM)) {
        return;
    }

    event.preventDefault();

    const button = event.submitter;
    // The encoding the browser itself would have sent it in.
    const body = new URLSearchParams(new FormData(form));

    if (button?.name) {
        body.append(button.name, button.value);
    }

    const place = placeOf(dialog, form, button ?? form);

    latest.set(form, body);
    refusalPlace(form, button).querySelectorAll('[data-server-error]').forEach((element) => element.remove());

    let response = null;
    let answer = null;

    try {
        response = await fetch(form.action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body,
        });
        answer = await response.json();
    } catch {
        // No answer, or not one for this script.
    }

    if (latest.get(form) !== body) {
        return;
    }

    const now = placeOf(dialog, form, button ?? form);

    if (now === null || now !== place) {
        letGo(form);
    } else if (response?.ok && typeof answer?.panel === 'string') {
        letGo(form);
        window.dispatchEvent(new CustomEvent('auth-password-link-sent', { detail: answer }));
    } else if (refuse(form, button, response?.status, answer)) {
        letGo(form);
    } else {
        sendWithThePage(form, button);
    }
});
