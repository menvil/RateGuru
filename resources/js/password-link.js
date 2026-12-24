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

// Whether the person is still where they pressed: the dialog not closed, nor gone to another of its screens; the game on
// the same step.
const stillThere = (dialog, form, pressed) => pressed.getClientRects().length > 0
    && (! dialog.contains(form) || window.Alpine.$data(dialog).open);

// Says what the server refused under the form's own field, drawn as the server would have drawn it. The button that sends
// the link straight from the sign-in screen has no field, and nothing to say it in.
const refuse = (form, status, answer) => {
    const template = form.querySelector('template[data-refusal]');
    const words = { [REFUSED]: answer?.errors?.email?.[0], [TOO_MANY]: template?.dataset.tooMany }[status];

    if (! template || ! words) {
        return false;
    }

    const refusal = template.content.firstElementChild.cloneNode(true);

    refusal.querySelector('li').textContent = words;
    template.before(refusal);

    const field = form.querySelector('input[type="email"]');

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

    form.querySelectorAll('[data-server-error]').forEach((element) => element.remove());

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

    if (! stillThere(dialog, form, button ?? form)) {
        letGo(form);
    } else if (response?.ok && typeof answer?.panel === 'string') {
        letGo(form);
        window.dispatchEvent(new CustomEvent('auth-password-link-sent', { detail: answer }));
    } else if (refuse(form, response?.status, answer)) {
        letGo(form);
    } else {
        sendWithThePage(form, button);
    }
});
