import { beforeEach, describe, expect, it, vi } from 'vitest';
import { component, html, jsonResponse, load, onScreen, recordNavigations, settle, stubFetch } from './support.js';

const messages = {
    failed: 'Something went wrong.',
    tooMany: 'Too many tries.',
    signsInWith: { google: 'Signs in with Google' },
    switchedOff: { google: 'Google sign-in is off' },
};

const emailForm = () => html(`
    <form data-email-step-url="/sign-in/email">
        <input type="hidden" name="_token" value="csrf-1">
        <input type="email" name="email">
        <button type="button" data-forgot>Forgot your password?</button>
    </form>
`);

describe('email-first', () => {
    let typingIn;

    beforeEach(async () => {
        vi.useFakeTimers();
        ({ typingIn } = await load('email-first'));
    });

    describe('asking what comes after the email', () => {
        it('posts the email with the form’s token and answers with the step and providers', async () => {
            const fetch = stubFetch({ step: 'provider', providers: [{ value: 'google', available: true }] });

            const answer = await window.rgAskEmailStep(emailForm(), 'a@example.com', messages);

            expect(answer).toEqual({ step: 'provider', providers: [{ value: 'google', available: true }] });
            const [url, init] = fetch.mock.calls[0];
            expect(url).toBe('/sign-in/email');
            expect(init.method).toBe('POST');
            expect(init.headers['X-CSRF-TOKEN']).toBe('csrf-1');
            expect(JSON.parse(init.body)).toEqual({ email: 'a@example.com' });
        });

        it('answers with no providers where the site names none', async () => {
            stubFetch({ step: 'password', providers: 'none' });

            await expect(window.rgAskEmailStep(emailForm(), 'a@example.com', messages)).resolves.toEqual({ step: 'password', providers: [] });
        });

        it('says what the server said of an address it refuses', async () => {
            stubFetch(jsonResponse({ errors: { email: ['That is not an email address.'] } }, { status: 422 }));

            await expect(window.rgAskEmailStep(emailForm(), 'nope', messages)).rejects.toThrow('That is not an email address.');
        });

        it('says its own words for a refusal that came without the server’s', async () => {
            stubFetch(new Response('<html>', { status: 422 }));

            await expect(window.rgAskEmailStep(emailForm(), 'nope', messages)).rejects.toThrow(messages.failed);
        });

        it('says when the visitor asks too often', async () => {
            stubFetch(jsonResponse({}, { status: 429 }));

            await expect(window.rgAskEmailStep(emailForm(), 'a@example.com', messages)).rejects.toThrow(messages.tooMany);
        });

        it('reloads a page that outlived its session', async () => {
            const navigations = recordNavigations();
            stubFetch(jsonResponse({}, { status: 419 }));

            await expect(window.rgAskEmailStep(emailForm(), 'a@example.com', messages)).rejects.toThrow(messages.failed);
            expect(navigations).toHaveLength(1);
        });

        it.each([
            ['no answer at all', new TypeError('offline')],
            ['a failure of the site', jsonResponse({ step: 'password' }, { status: 500 })],
            ['a step it does not know', jsonResponse({ step: 'shrug' })],
            ['an answer that is not JSON', new Response('<html>', { status: 200 })],
        ])('says its own words for %s', async (_, answer) => {
            stubFetch(answer);

            await expect(window.rgAskEmailStep(emailForm(), 'a@example.com', messages)).rejects.toThrow(messages.failed);
        });
    });

    describe('whether the person is typing', () => {
        it('is so in a text field of the container that is on screen', () => {
            const field = onScreen(html('<input type="text">'));
            field.focus();

            expect(typingIn(document.body)).toBe(true);
        });

        it.each(['button', 'submit', 'checkbox', 'radio', 'file'])('is not so on an input of type %s', (type) => {
            const field = onScreen(html(`<input type="${type}">`));
            field.focus();

            expect(typingIn(document.body)).toBe(false);
        });

        it('is so in a textarea and a select', () => {
            const area = onScreen(html('<textarea></textarea>'));
            area.focus();
            expect(typingIn(document.body)).toBe(true);

            const select = onScreen(html('<select><option>a</option></select>'));
            select.focus();
            expect(typingIn(document.body)).toBe(true);
        });

        it('is not so in a field of another container', () => {
            const box = html('<div></div>');
            const field = onScreen(html('<input type="email">'));
            field.focus();

            expect(typingIn(box)).toBe(false);
        });

        it('is not so in a field gone from the screen', () => {
            html('<input type="email">').focus();

            expect(typingIn(document.body)).toBe(false);
        });
    });

    describe('focusing a field once it is on screen', () => {
        it('focuses a field on screen at once', () => {
            const field = onScreen(html('<input type="password">'));

            window.rgFocusWhenShown(field);

            expect(document.activeElement).toBe(field);
        });

        it('looks for it again while it is not on screen yet, for about a second', () => {
            const field = html('<input type="password">');

            window.rgFocusWhenShown(field);
            vi.advanceTimersByTime(300);
            onScreen(field);
            vi.advanceTimersByTime(30);

            expect(document.activeElement).toBe(field);
        });

        it('stops looking after about a second', () => {
            const field = html('<input type="password">');

            window.rgFocusWhenShown(field);
            vi.advanceTimersByTime(1_100);
            onScreen(field);
            vi.advanceTimersByTime(1_000);

            expect(document.activeElement).not.toBe(field);
        });

        it('leaves the focus where the person is typing', () => {
            const search = onScreen(html('<input type="search">'));
            search.focus();
            const field = onScreen(html('<input type="password">'));

            window.rgFocusWhenShown(field);

            expect(document.activeElement).toBe(search);
        });

        it('asks nothing of a field that is not there', () => {
            expect(() => window.rgFocusWhenShown(null)).not.toThrow();
        });
    });

    describe('the sign-in screen', () => {
        const screen = (options = {}) => {
            const root = html(`
                <div>
                    <div data-email-first-panel="email"><input type="email" data-auth-initial-focus></div>
                    <div data-email-first-panel="password"><input type="password" data-auth-initial-focus></div>
                    <div data-email-first-panel="register"><input type="text" data-auth-initial-focus></div>
                    <p data-server-error>Those details are wrong.</p>
                </div>
            `);
            root.querySelectorAll('input').forEach((input) => onScreen(input));

            return component(window.rgEmailFirst({ messages, ...options }), { $root: onScreen(root) });
        };

        it('starts on the email, telling the page around it which step it is on', () => {
            const signIn = screen();

            signIn.init();

            expect(signIn.$dispatch).toHaveBeenCalledWith('auth-email-step', { step: 'email' });
        });

        it('focuses the email of a screen drawn on screen', () => {
            const signIn = screen();

            signIn.init();

            expect(document.activeElement).toBe(signIn.$root.querySelector('[data-email-first-panel="email"] input'));
        });

        it('goes on to the step the server names for the address, cleaned up', async () => {
            const ask = vi.fn(async () => ({ step: 'password', providers: [] }));
            window.rgAskEmailStep = ask;
            const signIn = screen();
            signIn.email = '  Someone@Example.COM ';

            await signIn.check(emailForm());

            expect(ask).toHaveBeenCalledWith(expect.any(HTMLFormElement), 'someone@example.com', messages);
            expect(signIn.step).toBe('password');
            expect(signIn.checking).toBe(false);
            expect(document.activeElement).toBe(signIn.$root.querySelector('[data-email-first-panel="password"] input'));
            expect(signIn.$dispatch).toHaveBeenLastCalledWith('auth-email-step', { step: 'password' });
        });

        it('says why the address did not go through, and stays on the email', async () => {
            window.rgAskEmailStep = vi.fn(async () => {
                throw new Error('Too many tries.');
            });
            const signIn = screen();

            await signIn.check(emailForm());

            expect(signIn.error).toBe('Too many tries.');
            expect(signIn.step).toBe('email');
            expect(signIn.checking).toBe(false);
        });

        it('takes no second press while an address is being looked up', () => {
            const ask = vi.fn(() => new Promise(() => {}));
            window.rgAskEmailStep = ask;
            const signIn = screen();

            signIn.check(emailForm());
            signIn.check(emailForm());

            expect(ask).toHaveBeenCalledTimes(1);
        });

        it('lets an answer that comes after Change move nothing', async () => {
            let answer;
            window.rgAskEmailStep = () => new Promise((resolve) => (answer = resolve));
            const signIn = screen();

            const checking = signIn.check(emailForm());
            signIn.change();
            answer({ step: 'register', providers: [] });
            await checking;

            expect(signIn.step).toBe('email');
            expect(signIn.checking).toBe(false);
        });

        it('takes away what the server refused for the last address on Change', () => {
            const signIn = screen({ step: 'password' });

            signIn.change();

            expect(signIn.$root.querySelector('[data-server-error]')).toBeNull();
            expect(signIn.step).toBe('email');
        });

        it('mounts the challenge once the new account’s step is shown', async () => {
            window.rgAskEmailStep = async () => ({ step: 'register', providers: [] });
            window.rgMountTurnstile = vi.fn();
            window.rgTrafficSignal = vi.fn();
            const signIn = screen();

            await signIn.check(emailForm());

            expect(window.rgMountTurnstile).toHaveBeenCalledWith(signIn.$root);
            // In the dialog the dialog counts the form shown.
            expect(window.rgTrafficSignal).not.toHaveBeenCalled();
        });

        it('counts the sign-up form itself on a standalone page', async () => {
            window.rgAskEmailStep = async () => ({ step: 'register', providers: [] });
            window.rgTrafficSignal = vi.fn();
            const signIn = screen({ page: true });

            await signIn.check(emailForm());

            expect(window.rgTrafficSignal).toHaveBeenCalledWith('signup_form', { mode: 'register', trigger: 'page' });
        });

        it('leaves the focus to the dialog while the dialog is shut', () => {
            const signIn = screen();
            signIn.$root.getClientRects = () => [];

            signIn.init();

            expect(document.activeElement).toBe(document.body);
        });

        it('leaves the focus with a field the person is typing in elsewhere on the page', async () => {
            window.rgAskEmailStep = async () => ({ step: 'password', providers: [] });
            const search = onScreen(html('<input type="search">'));
            const signIn = screen();
            search.focus();

            await signIn.check(emailForm());

            expect(document.activeElement).toBe(search);
        });

        it('names what a provider the account signs in with is', () => {
            const signIn = screen();

            expect(signIn.providerLine({ value: 'google', available: true })).toBe('Signs in with Google');
            expect(signIn.providerLine({ value: 'google', available: false })).toBe('Google sign-in is off');
            expect(signIn.providerLine({ value: 'facebook', available: true })).toBe('');
        });

        describe('Forgot your password?', () => {
            const press = (signIn, address) => {
                const form = emailForm();
                form.elements.email.value = address;
                const button = form.querySelector('[data-forgot]');
                let pressed;
                button.addEventListener('click', (event) => {
                    pressed = event;
                    signIn.forgotPassword(event);
                });
                button.click();

                return pressed;
            };

            it('opens the dialog’s own empty form when no address was typed', () => {
                const signIn = screen();
                signIn.error = 'An old error';

                const event = press(signIn, '   ');

                expect(event.defaultPrevented).toBe(true);
                expect(signIn.error).toBe('');
                expect(signIn.$dispatch).toHaveBeenCalledWith('open-auth-modal', { mode: 'forgot-password', blank: true });
            });

            it('leads a standalone page to the page that asks for the address', () => {
                const signIn = screen({ page: true, passwordRequestUrl: '#forgot-password' });

                press(signIn, '');

                expect(window.location.hash).toBe('#forgot-password');
                expect(signIn.$dispatch).not.toHaveBeenCalledWith('open-auth-modal', expect.anything());
            });

            it('sends the typed address along with the form', () => {
                const signIn = screen();

                const event = press(signIn, 'someone@example.com');

                expect(event.defaultPrevented).toBe(false);
                expect(signIn.email).toBe('someone@example.com');
            });

            it('stops at an address the field does not take', () => {
                const signIn = screen();

                const event = press(signIn, 'not an address');

                expect(event.defaultPrevented).toBe(true);
                expect(signIn.$dispatch).not.toHaveBeenCalledWith('open-auth-modal', expect.anything());
            });
        });
    });

    describe('a game’s sign-up', () => {
        const signUp = (options = {}) => {
            const root = html(`
                <div>
                    <input name="email">
                    <input name="name">
                    <input name="secret">
                    <div data-testid="game-signin-provider"><a href="#" data-signin-focus>Google</a></div>
                    <p data-server-error>Wrong.</p>
                </div>
            `);
            root.querySelectorAll('input, a').forEach((element) => onScreen(element));
            const [email, name, secret] = root.querySelectorAll('input');
            const game = component(window.rgGameSignIn({ messages, ...options }), {
                $root: root,
                $refs: { email, name, secret },
                $wire: { signUpStarted: vi.fn() },
            });
            game.email = 'Player@Example.com ';
            game.step = 'email';

            return game;
        };

        it('goes on to the details of a new account, counting the sign-up begun with the email', async () => {
            window.rgAskEmailStep = vi.fn(async () => ({ step: 'register', providers: [] }));
            const game = signUp({ screen: 'save-block' });

            await game.ask(emailForm());

            expect(window.rgAskEmailStep).toHaveBeenCalledWith(expect.any(HTMLFormElement), 'player@example.com', messages);
            expect(game.$wire.signUpStarted).toHaveBeenCalledWith('email', 'save-block');
            expect(game.step).toBe('details');
            expect(document.activeElement).toBe(game.$refs.name);
        });

        it('asks for an account’s password, and focuses it', async () => {
            window.rgAskEmailStep = async () => ({ step: 'password', providers: [] });
            const game = signUp();

            await game.ask(emailForm());

            expect(game.$wire.signUpStarted).toHaveBeenCalledWith('email');
            expect(game.step).toBe('password');
            expect(document.activeElement).toBe(game.$refs.secret);
        });

        it('leads an account made through a provider to that provider', async () => {
            window.rgAskEmailStep = async () => ({ step: 'provider', providers: [{ value: 'google', available: true }, { value: 'facebook', available: false }] });
            const game = signUp();

            await game.ask(emailForm());

            expect(game.step).toBe('provider');
            expect(document.activeElement).toBe(game.$root.querySelector('[data-signin-focus]'));
            expect(game.offers('google')).toBe(true);
            expect(game.offers('facebook')).toBe(false);
            expect(game.switchedOff('google')).toBe('Google sign-in is off');
        });

        it('asks nothing in a preview and goes on to the details', async () => {
            window.rgAskEmailStep = vi.fn();
            const game = signUp({ preview: true });

            await game.ask(emailForm());

            expect(window.rgAskEmailStep).not.toHaveBeenCalled();
            expect(game.$wire.signUpStarted).toHaveBeenCalledWith('email');
            expect(game.step).toBe('details');
        });

        it('says why the address did not go through', async () => {
            window.rgAskEmailStep = async () => {
                throw new Error('Too many tries.');
            };
            const game = signUp();

            await game.ask(emailForm());

            expect(game.error).toBe('Too many tries.');
            expect(game.checking).toBe(false);
            expect(game.$wire.signUpStarted).not.toHaveBeenCalled();
        });

        it('takes no second press while the first is being looked up', () => {
            window.rgAskEmailStep = vi.fn(() => new Promise(() => {}));
            const game = signUp();

            game.ask(emailForm());
            game.ask(emailForm());

            expect(window.rgAskEmailStep).toHaveBeenCalledTimes(1);
        });

        it('goes back to the email without what was refused', async () => {
            const game = signUp();
            game.step = 'password';
            game.providers = [{ value: 'google', available: true }];

            game.back();
            await settle();

            expect(game.step).toBe('email');
            expect(game.providers).toEqual([]);
            expect(game.$root.querySelector('[data-server-error]')).toBeNull();
            expect(document.activeElement).toBe(game.$refs.email);
        });
    });
});
