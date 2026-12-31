import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, jsonResponse, load, onScreen, settle, stubAlpine, stubFetch } from './support.js';

// The sign-in dialog with the form that emails the link (forgot-password-form), its refusal drawn as the server draws
// one, and the button that sends it.
const dialogMarkup = `
    <div data-auth-modal>
        <form data-password-link data-submit-once action="/forgot-password" method="post">
            <input type="hidden" name="_token" value="csrf-1">
            <input type="email" name="email" value="someone@example.com">
            <template data-refusal data-too-many="Too many tries, wait a minute."><div data-server-error><ul><li></li></ul></div></template>
            <button type="submit" name="purpose" value="reset">Email me a link</button>
        </form>
    </div>
`;

describe('password-link', () => {
    let alpine;
    let dialog;
    let form;
    let button;
    let place;
    let sent;

    const press = async (by = button) => {
        form.requestSubmit(by);
        await settle(40);
    };

    beforeEach(async () => {
        alpine = stubAlpine();
        await load('password-link');
        dialog = html(dialogMarkup);
        form = dialog.querySelector('form');
        button = onScreen(form.querySelector('button'));
        place = alpine.bind(dialog, { open: true, visit: 1 });
        sent = vi.fn();
        window.addEventListener('auth-password-link-sent', (event) => sent(event.detail));
        vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {});
    });

    it('asks for the link in place, with what the form and its button carry', async () => {
        const fetch = stubFetch({ panel: '<p>Sent</p>', email: 'someone@example.com', title: 'Check your email' });

        await press();

        const [url, init] = fetch.mock.calls[0];
        expect(url).toBe('http://localhost:3000/forgot-password');
        expect(init.method).toBe('POST');
        expect(init.headers.Accept).toBe('application/json');
        expect(Object.fromEntries(init.body)).toEqual({ _token: 'csrf-1', email: 'someone@example.com', purpose: 'reset' });
    });

    it('goes on to the screen that says the link was sent, and lets the form go', async () => {
        stubFetch({ panel: '<p>Sent</p>', email: 'someone@example.com', title: 'Check your email' });

        await press();

        expect(sent).toHaveBeenCalledWith({ panel: '<p>Sent</p>', email: 'someone@example.com', title: 'Check your email' });
        expect(form.hasAttribute('aria-busy')).toBe(false);
        expect(HTMLFormElement.prototype.submit).not.toHaveBeenCalled();
    });

    it('says under the field what the server refused, and puts the focus there', async () => {
        stubFetch(jsonResponse({ errors: { email: ['We cannot find that address.'] } }, { status: 422 }));
        const field = form.elements.email;
        field.value = 'typed@example.com';

        await press();

        expect(form.querySelector('[data-server-error] li').textContent).toBe('We cannot find that address.');
        expect(document.activeElement).toBe(field);
        // The address refused, as on a page that comes back with it: the words go once it is another.
        expect(field.defaultValue).toBe('typed@example.com');
        expect(form.hasAttribute('aria-busy')).toBe(false);
        expect(sent).not.toHaveBeenCalled();
    });

    it('says in its own words that the person asks too often', async () => {
        stubFetch(jsonResponse({ message: 'Too Many Attempts.' }, { status: 429 }));

        await press();

        expect(form.querySelector('[data-server-error] li').textContent).toBe('Too many tries, wait a minute.');
    });

    it('takes away the words of the last try as it asks again', async () => {
        stubFetch(jsonResponse({ errors: { email: ['Wrong.'] } }, { status: 422 }), new Promise(() => {}));
        await press();

        form.requestSubmit(button);

        expect(form.querySelector('[data-server-error]')).toBeNull();
    });

    it.each([
        ['no answer came', new TypeError('offline')],
        ['the session ran out', jsonResponse({ message: 'Page expired' }, { status: 419 })],
        ['the answer is not one for this script', new Response('<html>', { status: 200 })],
    ])('lets the browser post the form when %s, with the button pressed', async (_, answer) => {
        stubFetch(answer);
        let carried = null;
        HTMLFormElement.prototype.submit.mockImplementation(function () {
            carried = Object.fromEntries(new FormData(this));
        });

        await press();

        expect(HTMLFormElement.prototype.submit).toHaveBeenCalledTimes(1);
        expect(carried).toMatchObject({ email: 'someone@example.com', purpose: 'reset' });
        // As it was afterwards: the browser may bring this very page back.
        expect(form.querySelectorAll('input[type="hidden"]')).toHaveLength(1);
    });

    describe('a person who moved on meanwhile', () => {
        const answered = () => {
            let answer;
            stubFetch(() => new Promise((resolve) => (answer = resolve)));

            return (value) => answer(jsonResponse(value));
        };

        it('is left where they are when they shut the dialog', async () => {
            const answer = answered();
            const asking = press();

            place.open = false;
            answer({ panel: '<p>Sent</p>' });
            await asking;
            await settle(40);

            expect(sent).not.toHaveBeenCalled();
            expect(form.hasAttribute('aria-busy')).toBe(false);
        });

        it('is left where they are on another visit to the screen', async () => {
            const answer = answered();
            const asking = press();

            place.visit = 2;
            answer({ panel: '<p>Sent</p>' });
            await asking;
            await settle(40);

            expect(sent).not.toHaveBeenCalled();
        });

        it('is left where they are once the address is another', async () => {
            const answer = answered();
            const asking = press();

            form.elements.email.value = 'other@example.com';
            answer({ panel: '<p>Sent</p>' });
            await asking;
            await settle(40);

            expect(sent).not.toHaveBeenCalled();
            expect(HTMLFormElement.prototype.submit).not.toHaveBeenCalled();
        });
    });

    it('waits only for the latest request of a form sent again', async () => {
        const answers = [];
        stubFetch(() => new Promise((resolve) => answers.push(resolve)));

        form.requestSubmit(button);
        form.removeAttribute('aria-busy');
        form.requestSubmit(button);
        answers[0](jsonResponse({ panel: '<p>First</p>' }));
        await settle(40);
        expect(sent).not.toHaveBeenCalled();

        answers[1](jsonResponse({ panel: '<p>Second</p>' }));
        await settle(40);
        expect(sent).toHaveBeenCalledWith({ panel: '<p>Second</p>' });
    });

    it('says a refusal under the sign-in screen’s field for a button that sends the form from inside it', async () => {
        form.id = 'link';
        const step = html(`
            <form data-testid="email-step">
                <input type="email" name="typed" value="typed@example.com">
                <template data-refusal><div data-server-error><ul><li></li></ul></div></template>
                <button type="submit" form="link" name="purpose" value="reset">Forgot your password?</button>
            </form>
        `, dialog);
        form.querySelector('template').remove();
        const outside = onScreen(step.querySelector('button'));
        alpine.bind(step, { email: 'someone@example.com' });
        stubFetch(jsonResponse({ errors: { email: ['We cannot find that address.'] } }, { status: 422 }));

        await press(outside);

        expect(step.querySelector('[data-server-error] li').textContent).toBe('We cannot find that address.');
        expect(document.activeElement).toBe(step.querySelector('input[type="email"]'));
    });

    it('leaves alone a form on a page without the dialog', async () => {
        const fetch = stubFetch({});
        const elsewhere = html('<form data-password-link action="/forgot-password"><input type="email" name="email"><button>Send</button></form>');
        dialog.remove();
        const event = new Event('submit', { bubbles: true, cancelable: true });

        elsewhere.dispatchEvent(event);
        await settle();

        expect(event.defaultPrevented).toBe(false);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('leaves alone a second press submit-once has stopped', async () => {
        const fetch = stubFetch(() => new Promise(() => {}));

        form.requestSubmit(button);
        form.requestSubmit(button);
        await settle();

        expect(fetch).toHaveBeenCalledTimes(1);
    });
});
