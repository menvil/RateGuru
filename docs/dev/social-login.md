# Social sign-in (Google, Facebook)

RateGuru signs people in with Google and Facebook through
[Laravel Socialite](https://laravel.com/docs/socialite). The integration is
session-based like the rest of authentication: OAuth state is verified
against the session, nothing is ever `stateless()`, and a successful callback
ends in exactly the same place a password login does.

## Configuration

| variable | what it is |
|---|---|
| `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` | an OAuth 2.0 client of type "Web application" in Google Cloud Console |
| `FACEBOOK_CLIENT_ID` / `FACEBOOK_CLIENT_SECRET` | the App ID and App Secret of a Facebook app with the "Facebook Login" product |

Register these callbacks with the provider, on the `APP_URL` of the
environment (the callback path is fixed in `config/services.php` and
Socialite resolves it against the current application URL, so no environment
ever carries another one's callback):

```text
/auth/google/callback
/auth/facebook/callback
```

The four keys are listed, blank, in `.env.example` and in both server
environment templates (`infrastructure/templates/environment/`). Each
environment gets its own OAuth apps and its own values, set in that target's
`shared/.env`; the nightly backup carries them from there, so a host recovery
restores them with the rest of the environment file. A provider whose keys
are missing is treated as switched off — its buttons are hidden rather than
leading to the provider's error page (see
[Switching a provider off](#switching-a-provider-off)).

Nothing else is requested. Google is asked for `openid profile email`,
Facebook for the `email` permission with the `name` and `email` fields only.
No token, avatar or name is stored after the callback. The provider's email
is kept on the identity only to show which account is connected — see
[Connected accounts](#connected-accounts).

### Local development

- **Google** accepts `http://localhost:8000/auth/google/callback` as an
  authorized redirect URI, so a local `.env` with a test client works end to
  end. Add your own Google account as a test user while the OAuth consent
  screen is in "Testing".
- **Facebook** only completes a real login against an app in development
  mode with the callback on the app's configured domain, and with the
  signing-in person listed as a developer or test user of that app. The real
  Facebook integration is therefore verified on staging with that app
  configuration, not locally.

Automated tests need no real credentials: `phpunit.xml` sets placeholder
keys (so both providers count as available), the flows use
`Socialite::fake()`, and no test contacts a provider. Real credentials are
never committed; the `.env.example` values stay empty.

## Switching a provider off

Each provider has a switch in **Project settings → Sign-in methods**
(`project_settings.sign_in_providers`, see
[project settings](../admin/project-settings.md#sign-in-methods)). A provider
is **available** only while its switch is on *and* both of its keys are set;
a provider without keys would only show its own error page, so it counts as
off. `SocialProviderAvailability` is the one place that decides, and every
entry point asks it:

- the buttons on `/login`, `/register` and in the authentication modal list
  only available providers — with none, the "or" divider goes too;
- `SocialProviderGateway` refuses to redirect to an unavailable provider and
  refuses its callback (`auth.social.unavailable`), so a round trip started
  just before the switch was flipped does not finish after it — no sign-in,
  no registration, no connection;
- the Connected accounts card offers only available providers, keeps
  listing a connected one that was switched off (marked as such, so the
  person can still remove it), and a pending link parked for it is not
  completed;
- the last-sign-in-method rule counts only available providers: an account
  without a password cannot disconnect its last *working* way in.

**Nobody is locked out silently.** People already signed in stay signed in.
While an unavailable provider still has accounts linked to it, the login
side of every authentication screen names it and says how to get back in:
set a password through an emailed link, asked for with the ordinary "Forgot
your password?" too. An account that never had one gets a letter of its own,
about setting a password and not about resetting one (`mail.set_password`),
whichever button asked for it. After that they sign in with
email and password, and can connect another provider on their profile.

Existing identities are never deleted by switching a provider off: switched
back on, it works again for everyone who had it.

## How an identity maps to an account

The external identity is `provider + provider_user_id`, stored in
`social_accounts` (one row per identity, at most one identity per provider
per user — both enforced by unique indexes). The provider email decides
where a brand-new identity belongs; it never finds an account for an identity
that is already linked.

A provider **vouches** for an email when it is the authority for that
mailbox: Google for any `@gmail.com` or `@googlemail.com` address, and for an
address it reports with `email_verified: true` **and** a Workspace domain
(`hd`); Facebook for every address it reports, because it only completes a
registration after the address is confirmed.

Google's `email_verified` alone is not enough for any other address. A Google
account can be made on any mailbox, which Google confirms with a code once,
when the account is made — and a company or other third-party mailbox can
pass to someone else after that. Without the Workspace domain, the former
owner of the address would still sign in with its confirmation, straight into
the account of whoever holds the address now. Such an address takes the
pending-link path below instead: the person signs in to the existing account
once and Google is linked from then on. A new account made with it starts
unconfirmed and receives the usual verification email.

| callback | result |
|---|---|
| identity already linked | that account signs in (lifecycle-gated by `canAuthenticate`, exactly like a password login) |
| unknown identity, email unused | a new account: no password, username from `GenerateUniqueUsernameAction`, `Registered` fired; the email starts confirmed when the provider vouches for it |
| unknown identity, provider vouches, the account's email is **confirmed** | signs straight in and links the provider; the password and everything else stay |
| unknown identity, provider vouches, the account's email is **unconfirmed** | signs straight in and links the provider, and the account is taken over from whoever created it: email confirmed, password removed, every other session and "remember me" ended, reset links voided, the name replaced by the provider's and the display name, bio and website cleared, and the owner is told to set a new password |
| unknown identity, provider does **not** vouch, email belongs to an account | a **pending link** in the session; the person signs in to that account once (password or another provider) and the identity is linked |
| a connection started from the Connected accounts card, finished by the same signed-in account | the identity is attached to that account, whatever its email — unless that email is **another account's** address, or the account's own address is **unconfirmed** and the identity does not prove it, which are refused |
| a sign-in round trip whose callback finds the session signed in | refused: nothing is connected and the session never switches accounts |
| provider shares no email | refused; nothing is created |

The takeover case exists because an unconfirmed account may have been
registered by someone other than the mailbox owner, waiting for the owner
to arrive. `ClaimAccountWithVerifiedEmailAction` does it in one transaction,
after every linking rule has passed. Other sessions end through the
account's **session generation** (`users.session_generation`): every sign-in
records it in the session, the claim starts a new one, and
`EnsureSessionGenerationIsCurrent` signs any older session out on its next
request — whatever the session driver.

A pending link lives in the server-side session for ten minutes and is
consumed once, by the next successful sign-in of any kind. It only completes
when the signed-in account's email is the email the identity carried; it
never moves an identity between accounts and never replaces an existing one.

Email verification stays RateGuru's own where the provider does not vouch
for the address: such a new account receives the usual verification email.

An account created through a provider has no password. The profile page
offers it **Set a password** instead of the change-password form: it emails
a link as for a reset, in the letter about a first password, to the account's
own address, and the page it opens works while signed in, so only whoever
reads that mailbox can set the password. Deleting such an account is confirmed
with its email address instead of a password.

Following a reset link proves control of the mailbox, so a reset confirms
an address not yet confirmed. For an account registered with a password that
never confirmed any address it also — like the takeover above — revokes
every Google or Facebook link that cannot prove that address: the account
may have been registered, and linked, by someone waiting for the owner. Not
for an account made through a provider (that identity created it), not for
one that confirmed an address before and moved to another, and not when the
reset is finished in a session signed in to the same account: their links
are their holder's own.

## Connected accounts

The profile's **Connected accounts** card lists Google and Facebook with the
connected account's email and the date it was connected.

### Sign-in and connecting are different intents

Signing in with a provider and connecting one to an account share the same
redirect and callback, so the server records which of the two a round trip
is before it leaves for the provider:

- **OAuth state** (Socialite, bound to the session, never stateless) proves
  that a callback belongs to the round trip this session started. It says
  nothing about *why* the round trip was started, or for which account.
- **`SocialLinkContext`** is that second half. Pressing **Connect** posts to
  `profile.connected-accounts.store`, which writes the context — the
  signed-in user's id, the provider and the time, nothing else — into the
  server-side session right before the provider redirect. It lives ten
  minutes and is consumed by the first callback, whatever the outcome.
  `GET /auth/{provider}` never writes one and voids any abandoned one: that
  round trip is always a sign-in.
- The callback **never decides it is connecting because the session is
  signed in**. It connects only when the context exists, is fresh, names the
  callback's provider, and the session is signed in to the account that
  started it. A context that fails any of that — expired, another provider,
  another account, signed out — refuses the callback (`link_expired`): no
  sign-in, no registration, no link to anyone. Without a context, a
  callback that finds the session signed in is refused too
  (`already_signed_in`). Both refusals discard the OAuth state without
  asking the provider anything, so the same callback cannot be replayed
  into a sign-in later.

### Connecting and disconnecting

- Every outcome of a connection — success or refusal — lands back on the
  card (`ConnectedAccountsResponse`), with refusals in their own
  `connectedAccounts` error bag; a refused connection whose account has
  signed out lands on the login page instead.
- The connected account may use a **different email** than the RateGuru
  account: signing in to the provider during a connection this account
  started is the proof of ownership. It is refused when its email is another RateGuru account's
  address — that address belongs with the other account — and, as always,
  when the identity is already linked elsewhere or the account already has
  another identity of that provider.
- **Disconnect** asks for confirmation and deletes the identity. The last way
  into an account is never removed: an account without a password keeps at
  least one provider (`SignInMethods`), decided on the locked account row so
  two disconnects cannot race past it. The card explains why the button is
  missing instead of offering it.
- The **provider email** (`social_accounts.provider_email`) is refreshed on
  every sign-in through the identity, so the card shows the address the
  provider currently reports, or says that none was shared. It is never used
  to find an account and is deleted with the row.
- A **security email** goes to the account's own address whenever a provider
  is attached to an existing account — from the card, by signing in with a
  confirmed email, or by completing a pending link — and whenever one is
  disconnected. Both are queued and dispatched only after the change commits,
  in the recipient's language. A brand-new account and a repeat of a
  connection already made send nothing.
- An account whose address is **unconfirmed** connects nothing: the card
  shows its Connect buttons switched off, says to confirm the address and
  offers a new confirmation link, and the server refuses before leaving for
  the provider and again at the callback. An account made through a provider
  already has an identity and connects the other one as usual.

Account deletion (`AnonymizeUserAccountAction`) deletes every social
identity along with the rest of the private account state — see
[user lifecycle](../architecture/user-lifecycle.md).

### Confirming it is you

A signed-in session is not proof that whoever holds it holds the account: a
session left open or stolen carries the account without its holder. The
changes that would let such a session keep the account from its holder ask
for proof made in the last fifteen minutes (`RecentConfirmation`):

- **Connecting** or **disconnecting** a provider, for every account: a
  session that could connect a provider of its own could then confirm with
  it.
- **Changing the email** of an account without a password. An account with
  one gives its current password in the profile form, as before.

Setting a first password needs no proof: the link goes to the account's own
address, which cannot move without one.

The proof is the password, on Laravel's confirm-password page, or — for an
account without one — a sign-in again with a provider connected to it: the
same page offers those providers, the round trip is recorded in
`SocialLinkContext` with the purpose *confirm*, and the callback accepts only
the very identity connected to the account
(`ConfirmIdentityWithProviderAction`); any other account of that provider is
refused and confirms nothing. The provider is asked to make its own holder
prove themselves again: Facebook asks for the password
(`auth_type=reauthenticate`); Google, which offers applications no forced
sign-in, shows its account chooser (`prompt=select_account`). A browser
still signed in to the holder's Google account is as far as this proof
reaches. An account with a password always confirms with it. Both write the same session timestamp
(`auth.password_confirmed_at`). An account with neither a password nor a
provider that can be used right now is offered **Set a password** instead.
The person comes back to the change they were making and makes it again.

When an account's email changes, the address it replaces is told
(`EmailAddressChangedNotification`) — only a confirmed one, so the notice
reaches the person who proved they read it — with the new address masked
(`iv•••@example.com`: a mailbox can change hands), the way back to the
profile and the contact page.

## Google's own button, over the page

With **Project settings → Sign in with Google without leaving the page**
(`google_one_tap`) on, Google's own sign-in button takes the place of
Continue with Google — in the authentication modal, on `/login` and
`/register`, and in a game's sign-up — and a Full Result that hides the
result from guests may also let Google offer its sign-in card by itself
(**Google's sign-in card**, the step's `google_card`). The person picks their
Google account in Google's window over the page and never leaves it.

- The layout hands the page what Google's script needs only for a guest and
  only while it is on: `<meta name="rg-google-sign-in">` with the client ID,
  the script (`services.google.sign_in_script`), this session's nonce and the
  endpoint. Without it, every Google button stays the site's own link.
- Each Google link stands in a wrapper (`[data-google-sign-in]`, carrying the
  surface it is on). `resources/js/google-sign-in.js` loads Google's script
  once a wrapper is on screen, and only then, draws Google's button into it
  and hides the link only after that. A script that never loads leaves the
  link going to Google and back, as before.
- Google hands the page an ID token; the page posts it as a form to
  `POST /auth/google/one-tap` (`SocialAuthController::oneTap`). A form, not a
  fetch: it navigates, and the old page's requests end when the new page
  arrives. A request the page still had in flight could otherwise come back
  with the guest's cookie and undo the sign-in. The one a game sends on
  purpose — the press counted as its own Continue with Google — is awaited
  before the form goes. That holds as long as it answers within three
  seconds; after that the form goes anyway, and a count still on its way
  could, in that one case, still undo the sign-in.
- `GoogleIdTokenVerifier` trusts the token only when all of these hold:
  - Google signed it with a key it publishes now. The keys are kept as long
    as Google's cache header says, at most a day, and fetched again once a
    minute at most for a key rotated in.
  - The issuer is Google's.
  - The audience and the authorized party are this client.
  - It is in time, with a minute of clock leeway.
  - It carries the session's nonce (`GoogleSignInButton`). The nonce is spent
    once a token signs someone in, so a token never signs in twice.
- The claims then go through `SocialIdentityNormalizer` as a round trip's
  profile would, so Google vouches for an address only where it runs the
  mailbox. From there the sign-in is the callback's own
  (`SocialAuthController::signIn`): the same accounts are made, found or
  parked for linking, with the same way back and what it says flashed there.
  A token it cannot trust goes back the way a refused round trip does.
- The Google client needs this site in **Authorized JavaScript origins**,
  beside the redirect URI. The privacy page should name Google sign-in:
  Google's script runs on the page and keeps its own cookie (`g_state`) for
  the card's pauses.

Google's card is Google's to show. It appears only for a browser signed in to
Google. A person who closes it does not see it again for a while, and the
pause gets longer each time (about two hours, then a day, a week, four
weeks). That is per browser and per site, not for everyone. The button is
not held back that way.

## Where the code lives

- `App\Enums\SocialProvider` — the closed provider list; routes and the
  controller accept nothing else.
- `App\Support\Auth\SocialProviderGateway` — the only Socialite call site:
  scopes, fields, redirect, and the translation of expected OAuth failures
  (cancelled, refused, invalid state) into `SocialAuthenticationException`.
  Anything unexpected still reaches the normal exception handler and Sentry.
- `App\Actions\Auth\ResolveSocialLoginAction` — the account resolution
  above; `RegisterSocialUserAction`, `LinkSocialAccountAction`,
  `StorePendingSocialLinkAction` and `CompletePendingSocialLinkAction` are
  the individual writes.
- `App\Support\Auth\SocialProviderAvailability` — whether a provider can
  be used right now (admin switch and keys); `App\Queries\SocialProvidersInUseQuery`
  — which switched-off providers still have accounts, for the login notice.
- `App\Support\Auth\SocialLinkContext` — the server-side connection
  or confirmation intent the callback checks before it acts for a signed-in
  account.
- `App\Support\Auth\RecentConfirmation`,
  `App\Http\Controllers\Auth\ConfirmablePasswordController` and
  `App\Actions\Auth\ConfirmIdentityWithProviderAction` — confirming it is
  you; `App\Actions\Auth\RevokeUnprovenSignInIdentitiesAction` — the
  identities that go when the owner of an unconfirmed address takes the
  account back; `EmailAddressChangedNotification` — the notice to a replaced
  address.
- `App\Http\Controllers\Profile\ConnectedAccountController`,
  `App\Actions\Auth\UnlinkSocialAccountAction`,
  `App\Queries\UserConnectedAccountsQuery` and
  `resources/views/profile/partials/connected-accounts.blade.php` — the
  Connected accounts card; `SocialAccountConnectedNotification` and
  `SocialAccountDisconnectedNotification` — the security emails.
- `resources/views/components/auth/social-buttons.blade.php` — the two
  provider buttons, shown above the email/password form on `/login`,
  `/register` and in both states of the [authentication modal](auth-modal.md).
- `App\Support\Auth\GoogleSignInButton`, `GoogleIdTokenVerifier`,
  `resources/views/layouts/partials/google-sign-in.blade.php` and
  `resources/js/google-sign-in.js` — Google's own button and card, above.

Tests: `tests/Feature/Auth/Social*Test.php`,
`tests/Feature/Auth/SignInProviderSwitchesTest.php`,
`tests/Feature/Auth/UnconfirmedAccountSignInIdentityTest.php`,
`tests/Feature/Auth/ConfirmItIsYouTest.php`,
`tests/Feature/Profile/ConnectedAccountsTest.php`.
