# Authentication modal

Guests sign in, sign up and ask for a password reset link in one dialog
that opens over the page they are on. `/login`, `/register` and
`/forgot-password` stay fully functional: they are the fallback for a
direct URL, a new tab, a browser without JavaScript and an error page.

The modal is presentation only. It posts to the same `POST /login`,
`POST /register` and `POST /forgot-password`, links to the same
`/auth/google` and `/auth/facebook`, and runs the same controllers and
actions as the standalone pages. It adds no endpoint and no second way to
authenticate.

## Opening it

`<x-auth.modal />` is rendered once, in the application layout, for guests.
Anything that wants a guest to authenticate only names a mode:

```html
<button x-on:click="$dispatch('open-auth-modal', { mode: 'register' })">
```

`rgOpenAuthModal($event, mode, fallbackUrl)` wraps the same event for links
and buttons that must keep working where the dialog is absent: a modified
click is left to the browser, and a page without a dialog navigates to the
standalone page instead. The header links and the guest upload button use
it; later guest actions (comments, follows) can do the same.

A Livewire component whose server refuses a guest opens it from that
answer instead, with `App\Livewire\Concerns\OpensAuthModal`:
`$this->openAuthModal()` sends the same event, in login mode unless it
names another. A guest's vote, rating or comment vote asks through
`askGuestToAuthenticate()`: sign-in, as always, unless Project settings
offers sign-up instead (**Offer new guests sign-up when they vote**,
`guest_actions_open_sign_up`, off by default) to a browser no account has
signed up or signed in with — for the owner to try which brings more
accounts. Post, comment and rating votes do: the refusal is still
shown next to the buttons, and the dialog opens over the page, so the
attempt reaches the server and is still recorded in the security log.

The dialog opens only when signing in could let the vote through. A guest's
vote gets the answer a member would get instead, with no dialog, when:

- the post is no longer published (post votes, rating votes);
- the post still exists but no longer takes rating votes (rating votes);
- the rating option is switched off or archived (rating votes);
- the comment is hidden or deleted, or its post no longer takes votes
  (comment votes).

### What opened it

The registration funnel counts what opened the dialog (`App\Enums\AuthTrigger`,
`docs/architecture/traffic.md`, "Registration steps"). The event's detail
names it beside the mode: `{ mode, trigger }`. `rgOpenAuthModal` reads it from
the element clicked (`data-auth-trigger`: `header_signup`, `header_login` and
`upload` in the header); `openAuthModal($mode, $trigger)` sends it from a
component (`vote`, `rating`, `comment_vote`, `game`), and the bar of a guest's
waiting votes sends `waiting_votes` (`docs/architecture/guest-votes.md`). While
votes wait, the dialog lists them above its sign-in (`WaitingVotesSummary`). The dialog keeps the
opener while it stays open — a switch between its states names none — and
tells the tracker the state it shows and the opener each time it shows a form
(`rgTrafficSignal('signup_form', { mode, trigger })`): `login` for the email
first, `register` once the email turns out to need a new account. The
standalone pages name themselves (`data-rg-traffic-mode="login"`,
`data-rg-traffic-trigger="page"`), and their screen sends `register` the same
way.
An opener the server doesn't know counts as `other`. The tracker's signals of a
page go one after another (`resources/js/traffic.js`), each once the one
before has its answer, so the first opener of a visit is the first the person
used, whatever order the network would deliver them in.

The security log (`App\Support\Observability\GuestVoteAttemptLog`) is
best-effort and normally limited: one visitor address writes at most 30
attempts a minute, then one line saying it was cut off, and nothing more
until the minute is over. The limit is counted in the cache, and fails open:
while the cache cannot be reached, every attempt is written. A failure to
write the log never changes the refusal.

## One sign-in screen, and the reset-link request

Login and registration are one screen of the one dialog: the email first,
then what it needs (`<x-auth.email-first>`). The reset-link request is the
dialog's other state (`App\Enums\AuthModalMode::ForgotPassword`). "Forgot
your password?" in the login step and "Set a password" in the provider step
email the link at once to the address on screen (`<x-auth.password-link-form>`),
and the dialog comes back in that state, saying where the link went: nobody
types an address twice. "Set a password" marks its request (`_auth_set_password`),
and the screen speaks of setting a password, not of resetting one. A game's
sign-up does the same. On the email step, before Continue, "Forgot your
password?" emails the link the same way to the address in the field; with the
field empty it switches to the state's form instead, empty even after a link
was sent, without navigation (on the standalone page it goes to
`/forgot-password`, and is a link there without a script). "Set a password"
in the notice of a switched-off provider switches to the state's form without
navigation, reload or URL change, with whatever address was typed so far in it
(on the standalone page it is a link to `/forgot-password`); the link at the
bottom leads back. The notice goes once the address turns out to be an
account's with no password: the provider step says the same, and sends the
link. There are no tabs, and
nothing switches between login and registration: the email decides. The screen
is `<x-auth.panel>`, in a fixed order:

1. Google, then Facebook (`<x-auth.social-buttons>`)
2. the `or` divider
3. the email, and Continue
4. what the email needs, asked of `POST /sign-in/email`
   (`EmailSignInController`, `EmailSignInQuery`):
   - **password** — an account with a password: the login form
     (`<x-auth.login-form email-first>`), the email shown above it with
     Change;
   - **register** — no account has the email: the rest of the registration
     form (`<x-auth.register-form email-first>`): name, password and its
     confirmation, the age box, the screening;
   - **provider** — an account made through Google or Facebook with no
     password: which one signs it in (or that it is switched off), and Set a
     password.

The dialog is named for the step: Log in or Create account as it was opened,
then Log in for a password and Create account for a new account. The
registration form counts as shown (`signup_form` with `mode: register`) only
once its step is: Sign up opens the email first, like Log in. A failed
submission comes back on its own step, its marker field (`_auth_mode`) naming
it, with what was typed and its errors.

The check says whether an address has an account, as a sign-up refusing a
taken address always has. It answers guests only and a client ten times a
minute (`throttle:10,1,email-sign-in`). Addresses are lowered before they are
checked and sent, as a sign-up requires them.

The reset-link state is that panel without providers: its form
(`<x-auth.forgot-password-form>`), its primary button, and the way back to
login. Once the link is sent, the form gives way to a screen that says where
it went (`<x-auth.reset-link-sent>`): Change brings the form back with the
address in it, and Send again asks for another link for the same address. That
second request marks itself (`_auth_resend`): once sent, the screen says it was
sent again, and a refusal comes back to the same screen.

In the dialog, and in a game's sign-up, these forms are answered without a
reload (`data-password-link`, `resources/js/password-link.js`), so the page
under the dialog stays as the person left it. The script asks for JSON, and
`PasswordResetLinkController` answers with the dialog's title and the very
panel a whole page would have drawn (`auth.password-link-sent`), which the
dialog puts in its place (`rgAuthModal.draw`). What was refused is said under
the address of a form that has a field for it. Anything else — a refusal of
the buttons without one, no answer, a session run out — is posted by the
browser, as it is on the standalone pages and without a script. A person who
closed the dialog, went on to another of its screens or typed another address
meanwhile is left where they are.

An address is sent one link a minute. Asked for sooner — a second click on the
button, more often than not — no other is sent, and that is no error: the same
screen comes up, with when another can be asked for (`<x-auth.link-wait>`).
"Set a password" in the profile and on the confirmation page answers the same
way (`SendPasswordResetLinkAction`). A link whose mail failed to go out is
forgotten, so that trying again sends one.

The forms of these screens are marked `data-submit-once`: a second press while
the first is on its way is not taken (`resources/js/submit-once.js`), or the
browser would show the answer to the second and never the first one's.

What the server refused is drawn with the page (`data-server-error`). It goes
when the dialog is closed and opened anew, when the person moves to its other
screen, goes back to the email, or types another address for a reset link —
the page may stay open long after the refusal stopped being true.

A step with no field in it — which provider an account signs in with, a link
sent — gives the focus to its words, not to a link: a screen reader reads them
out, and no focus ring appears that the person did not call up with Tab.

The standalone pages render the very same panel, so the two surfaces cannot
drift apart; `/login` and `/register` are the same screen. The guest layout
loads Livewire's script for Alpine, which the screen steps with. The
providers lead: most people sign up and come back with one of them, a tap
instead of a form. They read "Continue with …", because the provider flow
decides on its own whether it signs in, signs up or links. With no provider
available the email stands alone, and without the divider.

All forms are in the DOM at once, so ids are prefixed by surface and form
(`modal-email-first`, `page-register-name`, `modal-forgot-password-email`, …).

## Coming back to the same page

A modal submission marks itself and says where it was opened:

| field | value |
|---|---|
| `_auth_surface` | `modal` |
| `_auth_mode` | `login`, `register` or `forgot-password` |
| `_auth_return_to` | the current path and query string |

The return path is a claim from the browser, never a destination.
`App\Support\Auth\AuthReturnUrl` is the only thing that may turn it into a
redirect, and it keeps local paths only: one leading slash, no scheme, host,
backslash, control character or whitespace. Anything else becomes `/`.

`App\Support\Auth\AuthSurfaceContext` then decides where a response goes:

| outcome | standalone page | modal |
|---|---|---|
| success | as before (`intended`, or the dashboard) | the page it was opened on, through Laravel's intended URL |
| validation failure | back to the page, default error bag | the page it was opened on, `authModal` error bag |
| reset link sent | `/forgot-password`, saying where it went | the page it was opened on, modal open in the reset-link state, saying so |
| expected provider failure | `/login` with the message | the page it was opened on, modal open in the mode it started in |
| pending social link | `/login` with the message | the page it was opened on, modal open in **login** mode |

For Google and Facebook the context crosses the provider round trip in the
server-side session and is consumed by the callback.

## When it opens by itself

Only for an explicit reason: the previous request was a form post carrying
`_auth_surface=modal` that failed validation, a reset link requested from
the modal went out, or a provider round trip that started in the modal
ended in an expected failure or a pending link
(`App\Support\Auth\AuthModalState`). Validation errors of any other form on
the page never open it, and its own errors live in the `authModal` bag so
they never appear in another form.

## Screening a sign-up

`POST /register` is the one way to sign up with a password, from the modal,
the standalone page and the form inside a game. After its fields are valid
and before an account exists, `App\Actions\Auth\ScreenRegistrationAction`
checks, in this order:

1. a hidden field people never fill in (`<x-auth.registration-guard>`);
2. how long the form took: a stamp signed for this session, at least two
   seconds old, kept when the form is drawn again after an error;
3. about how many accounts the network created: five an hour and fifteen a
   day per IPv4 address or IPv6 `/64`. A typo spends nothing, and a sign-up
   that loses its address to another one gives its count back, unless it is
   the only one counted in that window. The count is close rather than exact:
   a database failure just before the insert keeps its count, and a release
   landing just after a window ended takes one from the next;
4. the address: a throwaway domain (`propaganistas/laravel-disposable-email`,
   subdomains included, its list updated weekly), or another spelling of a
   Gmail mailbox an account already has (`users.email_canonical`);
5. Cloudflare Turnstile, last, so a mistake elsewhere does not spend its
   single-use token.

`REGISTRATION_SCREENING_MODE` says what happens to what they find:

| mode | effect |
|---|---|
| `off` | nothing is checked (the test suite) |
| `report` | written to the security log, and the sign-up goes through |
| `enforce` | written to the security log, and refused with one generic message |

A blank or unknown value reads as `report`. A sign-up form sent, and one
refused — by its rules (an address already taken apart from any other
mistake, recorded before the form goes back), by these checks in `enforce`
(`RegistrationRefusedException` carries why), or for an address another
sign-up took first — are registration steps of the browser's visit
(`docs/architecture/traffic.md`, "Registration steps"); `report` refuses
nothing, so it records no refusal. Never a value the form held. The log line carries the reasons
and the browser's bot flags, never the name or the address. A refusal only
about the address is shown on the email field, in the words a mistyped or
taken address gets; any other is the one generic message. A new address on
the profile gets the same address check (`ScreenEmailChangeAction`). The
Gmail check reads before the account is written and takes no lock, so two
sign-ups at the same moment can both pass it. Signing in with Google or
Facebook is not screened and matches an exact address only: someone whose
alias another person registered gets a separate account for their own address.

The list of throwaway domains is replaced whole (`DisposableDomainList`). A
failed update keeps the list it had, and a stored list that cannot be read
gives way to the one the package ships with. `pp.ua`, `it.com`, `za.com` and
`msk.ru` are exempt as whole zones (`disposable-email.whitelist`), because they
hold the domains of unrelated people. A throwaway service on one is still
caught by its own entry in the list; one not listed yet passes this check.

When the cache holding the counts cannot be reached, the log line gives the
reason `limits_unavailable`. `report` still lets the sign-up through, and
`enforce` refuses it, because the limits could not be applied.

### Turnstile

Set `TURNSTILE_SITE_KEY` and `TURNSTILE_SECRET_KEY` from one widget in the
Cloudflare dashboard, with the site's domains on it. Without both there is no
widget and no check. `resources/js/turnstile.js` loads Cloudflare's script
only when a sign-up form is on screen: the sign-in screen on its register
step, in the dialog or on a standalone page, or the details step of the form
inside a game.

The contact page's form carries the same check with an action of its own
(`auth.human-check`, `ScreenContactMessageAction`): a token solved for one form
does not open the other. It is always enforced there, and while Cloudflare
cannot be asked three messages an hour from one network still go through.

| Cloudflare's answer | `report` | `enforce` |
|---|---|---|
| passed | goes through | goes through |
| missing, wrong, expired or reused token | logged, goes through | refused |
| cannot be reached, or refuses our secret | past one account per address an hour, logged, goes through | one account per address an hour |

A refused secret is also reported as an error. Cloudflare's testing keys work
everywhere except production. A browser without JavaScript cannot pass the
challenge under `enforce`; the form says so, and Google and Facebook still
work.

## The shared modal

`<x-ui.modal>` gained opt-in props, all off by default:

| prop | effect |
|---|---|
| `trap-focus` | focus stays inside, returns to the trigger on close, page scroll is locked while open |
| `close-on-escape` | Escape closes the dialog |
| `fit-viewport` | the dialog never exceeds the viewport: the header stays put, the body scrolls |
| `below-header` | a page-level dialog is laid out between the app header and the bottom of the screen, with equal gaps; used by the image viewers, not by the authentication modal (which lives inside the header and covers it) |
| `sheet-on-phones` | on a screen narrower than 640 pixels or lower than 500 — a phone held upright or on its side, or a browser window that short, which has no room for a dialog in the middle either — the dialog comes up from the bottom as a sheet: the whole width upright, 560 pixels in the middle on its side, a handle on top; pulled down by the handle or the title row past 90 pixels, it closes (`rgSheetSwipe` in `resources/js/modal.js`; the rules are in `resources/css/site/sheet.css`). Tablets and computers keep the dialog in the middle. Used by the authentication modal, whatever opened it |

Tests: `tests/Feature/Auth/AuthModal*Test.php`,
`tests/Unit/Support/Auth/AuthReturnUrlTest.php`,
`tests/Browser/AuthModalBrowserTest.php`.
