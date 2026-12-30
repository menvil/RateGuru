import { beforeEach, describe, expect, it, vi } from 'vitest';
import { component, html, load, onScreen, recordNavigations, stubAlpine } from './support.js';

// The dialog as the server draws it: the sign-in screen (email-first) and the reset-link request, each with the field
// its typing starts in, and the links and inputs that carry the page to come back to.
const dialogMarkup = `
    <div data-auth-modal>
        <div data-auth-panel="sign-in">
            <div data-email-first-step="email">
                <input type="email" data-auth-initial-focus>
            </div>
            <form><input type="hidden" name="return" data-auth-return-input></form>
            <a href="/auth/google?x=1" data-auth-return-link>Google</a>
        </div>
        <h2 data-auth-title="forgot-password">Forgot your password?</h2>
        <div data-auth-panel="forgot-password">
            <form><input type="email" name="email" data-auth-initial-focus></form>
        </div>
        <p data-server-error>Those details are wrong.</p>
    </div>
`;

describe('auth-modal', () => {
    let alpine;
    let root;
    let signIn;
    let resetForm;

    const dialog = (options = {}) => component(window.rgAuthModal(options), { $root: root });

    beforeEach(async () => {
        vi.useFakeTimers();
        alpine = stubAlpine();
        await load('auth-modal');
        root = html(dialogMarkup);
        root.querySelectorAll('[data-auth-initial-focus]').forEach((field) => onScreen(field));
        signIn = alpine.bind(root.querySelector('[data-email-first-step]'), { step: 'email', email: '', change: vi.fn() });
        resetForm = alpine.bind(root.querySelector('[data-auth-panel="forgot-password"] form'), { changing: false });
        window.rgTrafficSignal = vi.fn();
        window.rgMountTurnstile = vi.fn();
        window.history.replaceState(null, '', '/posts/7?sort=top');
    });

    describe('its states', () => {
        it.each([
            ['login', 'login'],
            ['register', 'register'],
            ['forgot-password', 'forgot-password'],
            ['anything else', 'login'],
        ])('opens in %s as %s', (mode, shown) => {
            expect(dialog({ mode }).mode).toBe(shown);
        });

        it('starts shut unless the server opened it', () => {
            expect(dialog().open).toBe(false);
            expect(dialog({ open: 1 }).open).toBe(true);
        });
    });

    describe('opened by the server', () => {
        it('points every form and provider link at the page the person is on', () => {
            dialog({ open: true }).init();

            expect(root.querySelector('[data-auth-return-input]').value).toBe('/posts/7?sort=top');
            const link = new URL(root.querySelector('[data-auth-return-link]').href);
            expect(link.searchParams.get('_auth_return_to')).toBe('/posts/7?sort=top');
            expect(link.searchParams.get('x')).toBe('1');
        });

        it('tells the traffic tracker a sign-in form was shown', () => {
            dialog({ open: true }).init();

            expect(window.rgTrafficSignal).toHaveBeenCalledWith('signup_form', { mode: 'login', trigger: 'other' });
        });

        it('does nothing while it stays shut', () => {
            dialog().init();

            expect(window.rgTrafficSignal).not.toHaveBeenCalled();
            expect(root.querySelector('[data-auth-return-input]').value).toBe('');
        });
    });

    describe('opening it', () => {
        it('opens in the state asked for, naming what opened it', () => {
            const modal = dialog();

            modal.show({ mode: 'register', trigger: 'upload' });

            expect(modal.open).toBe(true);
            expect(modal.trigger).toBe('upload');
            // Sign up starts from the email, like Log in: the registration form is not shown yet.
            expect(window.rgTrafficSignal).toHaveBeenCalledWith('signup_form', { mode: 'login', trigger: 'upload' });
        });

        it('names the post of a post’s page for the tracker', () => {
            html('<article data-rg-post="42"></article>');

            dialog().show({ mode: 'login' });

            expect(window.rgTrafficSignal).toHaveBeenCalledWith('signup_form', { post: '42', mode: 'login', trigger: 'other' });
        });

        it('keeps what opened it when it moves between its own states', () => {
            const modal = dialog();
            modal.show({ mode: 'login', trigger: 'header' });

            modal.show({ mode: 'forgot-password' });

            expect(modal.trigger).toBe('header');
        });

        it('counts each screen shown', () => {
            const modal = dialog();

            modal.show({ mode: 'login' });
            modal.show({ mode: 'forgot-password' });

            expect(modal.visit).toBe(2);
        });

        it('starts the sign-in screen from the email again when opened anew, and takes away the last try’s words', () => {
            dialog().show({ mode: 'login' });

            expect(signIn.change).toHaveBeenCalled();
            expect(root.querySelector('[data-server-error]')).toBeNull();
        });

        it('takes away the last try’s words when the open dialog goes to its other screen', () => {
            const modal = dialog({ open: true, mode: 'login' });

            modal.show({ mode: 'forgot-password' });

            expect(root.querySelector('[data-server-error]')).toBeNull();
            expect(signIn.change).not.toHaveBeenCalled();
        });

        it('keeps the step and the words when the open dialog only changes its name on the same screen', () => {
            const modal = dialog({ open: true });
            signIn.step = 'password';
            modal.mode = 'login';

            modal.show({ mode: 'login' });

            expect(signIn.change).not.toHaveBeenCalled();
            expect(root.querySelector('[data-server-error]')).not.toBeNull();
        });

        it('focuses the first field of the form on screen once the focus trap has the dialog', () => {
            dialog().show({ mode: 'login' });
            vi.advanceTimersByTime(50);

            expect(document.activeElement).toBe(root.querySelector('[data-auth-panel="sign-in"] input[type="email"]'));
        });

        it('asks for the field again until it is on screen, for about a second', () => {
            const field = root.querySelector('[data-auth-panel="forgot-password"] input');
            field.getClientRects = () => [];

            dialog().show({ mode: 'forgot-password' });
            vi.advanceTimersByTime(400);
            onScreen(field);
            vi.advanceTimersByTime(50);

            expect(document.activeElement).toBe(field);
        });

        it('leaves the focus in a field of the form the person is already in', () => {
            const other = root.querySelector('[data-auth-return-input]');
            other.type = 'text';
            other.focus();

            dialog().show({ mode: 'login' });
            vi.advanceTimersByTime(1_000);

            expect(document.activeElement).toBe(other);
        });

        it('stops looking for the field once the dialog is shut', () => {
            const modal = dialog();
            modal.show({ mode: 'login' });
            modal.open = false;

            vi.advanceTimersByTime(1_000);

            expect(document.activeElement).toBe(document.body);
        });
    });

    describe('the reset-link form', () => {
        const field = () => root.querySelector('[data-auth-panel="forgot-password"] input[type="email"]');

        it('takes the address typed on the sign-in screen', () => {
            signIn.email = 'someone@example.com';

            dialog().show({ mode: 'forgot-password' });

            expect(field().value).toBe('someone@example.com');
        });

        it('keeps an address typed into the form itself while the sign-in screen’s is the same', () => {
            const modal = dialog({ carried: 'someone@example.com' });
            signIn.email = 'someone@example.com';
            field().value = 'typed@example.com';

            modal.show({ mode: 'forgot-password' });

            expect(field().value).toBe('typed@example.com');
        });

        it('takes another address typed on the sign-in screen since, and shows the form again', () => {
            const modal = dialog({ carried: 'first@example.com' });
            signIn.email = 'second@example.com';
            field().value = 'first@example.com';

            modal.show({ mode: 'forgot-password' });

            expect(field().value).toBe('second@example.com');
            expect(resetForm.changing).toBe(true);
            expect(modal.carried).toBe('second@example.com');
        });

        it('comes empty when asked for blank from an email step with no address', () => {
            const modal = dialog({ carried: 'first@example.com' });
            signIn.email = 'first@example.com';
            field().value = 'typed@example.com';

            modal.show({ mode: 'forgot-password', blank: true });

            expect(field().value).toBe('');
            expect(resetForm.changing).toBe(true);
            expect(modal.carried).toBe('');
        });

        it('is not counted by the traffic tracker', () => {
            dialog().show({ mode: 'forgot-password' });

            expect(window.rgTrafficSignal).not.toHaveBeenCalled();
        });

        it('gives way to the screen that says the link was sent, and logging in goes on with that address', () => {
            const modal = dialog({ open: true, mode: 'forgot-password' });
            signIn.email = 'old@example.com';

            modal.show({ mode: 'forgot-password', sent: { email: 'new@example.com', title: 'Check your email', panel: '<p data-testid="sent">Sent</p>' } });

            expect(root.querySelector('[data-testid="sent"]')).not.toBeNull();
            expect(root.querySelector('[data-auth-title="forgot-password"]').textContent).toBe('Check your email');
            expect(signIn.change).toHaveBeenCalled();
            expect(signIn.email).toBe('new@example.com');
            expect(modal.carried).toBe('new@example.com');
        });
    });

    describe('the sign-in screen moving on', () => {
        it('is named for an account’s password', () => {
            const modal = dialog({ open: true, mode: 'register' });

            modal.stepped('password');

            expect(modal.mode).toBe('login');
        });

        it('is named for a new account, counts the form and mounts its challenge', () => {
            const modal = dialog({ open: true, mode: 'login' });
            modal.trigger = 'vote';

            modal.stepped('register');

            expect(modal.mode).toBe('register');
            expect(window.rgTrafficSignal).toHaveBeenCalledWith('signup_form', { mode: 'register', trigger: 'vote' });
            expect(window.rgMountTurnstile).toHaveBeenCalledWith(root.querySelector('[data-auth-panel="sign-in"]'));
        });

        it('goes back to the state it was opened in on the email', () => {
            const modal = dialog();
            modal.show({ mode: 'register' });
            modal.stepped('password');

            modal.stepped('email');

            expect(modal.mode).toBe('register');
        });

        it('keeps the reset-link request’s own name', () => {
            const modal = dialog({ open: true, mode: 'forgot-password' });

            modal.stepped('register');

            expect(modal.mode).toBe('forgot-password');
            expect(window.rgTrafficSignal).not.toHaveBeenCalled();
        });

        it('changes nothing in a shut dialog but the count of screens', () => {
            const modal = dialog();

            modal.stepped('register');

            expect(modal.mode).toBe('login');
            expect(modal.visit).toBe(1);
        });

        it('reads the step of a failed submission from the screen when Alpine has none', () => {
            root.querySelector('[data-email-first-step]').dataset.emailFirstStep = 'register';
            delete window.Alpine.$data;
            window.Alpine.$data = () => undefined;

            expect(dialog().step()).toBe('register');
        });
    });

    describe('opening it from anywhere', () => {
        const link = () => html('<a href="/login" data-auth-trigger="header">Log in</a>');

        it('opens the dialog in the mode named, with what opened it', () => {
            const opened = vi.fn();
            window.addEventListener('open-auth-modal', (event) => opened(event.detail));
            const anchor = link();
            anchor.addEventListener('click', (event) => window.rgOpenAuthModal(event, 'register'));

            const event = new MouseEvent('click', { cancelable: true });
            anchor.dispatchEvent(event);

            expect(event.defaultPrevented).toBe(true);
            expect(opened).toHaveBeenCalledWith({ mode: 'register', trigger: 'header' });
        });

        it('leaves a modified click to the browser', () => {
            const opened = vi.fn();
            window.addEventListener('open-auth-modal', opened);
            const anchor = link();
            anchor.addEventListener('click', (event) => window.rgOpenAuthModal(event, 'login'));

            const event = new MouseEvent('click', { cancelable: true, metaKey: true });
            anchor.dispatchEvent(event);

            expect(event.defaultPrevented).toBe(false);
            expect(opened).not.toHaveBeenCalled();
        });

        it('goes to the standalone page where the page has no dialog', () => {
            root.remove();

            window.rgOpenAuthModal(null, 'login', '#login');

            expect(window.location.hash).toBe('#login');
        });

        it('leaves a link without a dialog to its own href', () => {
            root.remove();
            const navigations = recordNavigations();

            expect(() => window.rgOpenAuthModal(null, 'login')).not.toThrow();
            expect(navigations).toEqual([]);
        });
    });
});
