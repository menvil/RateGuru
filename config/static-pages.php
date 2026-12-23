<?php

// Seeded into a new project once, before it has a name of its own, so the text
// names no site: the page shows the project's name above it, and the project
// edits the text from then on. A page a later release adds gets its text here
// on the next deploy (docs/i18n/project-translation-lifecycle.md, "Static
// pages"). Markdown, its HTML stripped (App\Support\Pages\PageMarkdown).
// The content alone: a page's title is application text, lang/{locale}/ui.php
// `page_titles`, and the keys here name the pages the application has.
// What the legal pages say is taken from docs/legal/data-inventory.md: a
// change there that these pages contradict changes them too.
return [
    'defaults' => [
        'about' => [
            'en' => [
                'content' => <<<'MD'
A community for sharing pictures, rating them and seeing how other people rate them.

Members post pictures, vote and rate them, comment and follow the people whose posts they like. There are also short games that ask you to pick between pictures and show where your taste stands.

- [Community guidelines](/guidelines): what may be posted here.
- [Terms of use](/terms): the rules of using the site.
- [Privacy policy](/privacy) and [cookies](/cookies): what we collect and why.
- [Copyright](/copyright): how to have your work taken down.

Questions, ideas or a problem: write to us on the [contact page](/contact).
MD,
            ],
        ],
        'privacy' => [
            'en' => [
                'content' => <<<'MD'
This policy explains what personal data this site collects, why, how long we keep it, who else receives it and what you can ask of us. It covers the site and everything on it.

## Who we are

The site is run by its operator, who decides what is collected and why. For anything about your data, write to us on the [contact page](/contact).

## What we collect

**Your account.** When you sign up: a name, a username, your email address and a password (stored only as a one-way hash). If you sign in with Google or Facebook, we receive your name and email address from them and keep which account you used — never your password there or your contacts. You may add a display name, a short bio, a website and a picture. We keep when you confirmed your address, your language and theme, and when you last visited.

**Where you sign up and visit from.** The country and city your connection comes from, looked up in a database kept on our own server, when you sign up and when you start a new visit — only the latest visit is kept. We keep a scrambled form of your address (a keyed hash) to spot fake and duplicate accounts. We keep the address itself only if the site's operators switch that on to fight abuse.

**What you post.** Your posts, pictures and videos, titles, descriptions, tags, comments, votes, ratings, saved posts, follows and reports. Pictures are re-encoded when you upload them, which removes their hidden data such as camera details and location. Your profile, your published posts and comments and your follower counts are public. Your votes and ratings are private unless you choose to show them; saved posts are always private.

**How the site is used.** To count visits, to know which ads and links bring people here, and to tell people from bots, the site sets a cookie with a random identifier (see [cookies](/cookies)) and records, for each visit: where it came from (the referring site, the ad network, campaign and placement, and campaign tags in the link), the page it landed on, the device type, the country, region and city, the network it came from, the browser and operating system family, the first language of the browser, and which steps followed — opening a post, voting, playing a game, signing up. We record a keyed hash of your address, never the address itself. When an ad brought you, the network's own click identifier is kept so we can tell the network which of its clicks led anywhere.

**Whether a visit looks like a person's.** A landing page may measure, in your browser, whether it was on screen, how long it took to load, whether and when you first touched, clicked, typed or scrolled it, and a few facts about the browser — its time zone, first two languages, system, screen and window size, touch points, processor cores, memory, the number of plugins, whether its graphics are drawn by software, whether it is controlled by automation software, and whether the page is inside another site's frame. These are compared with what the browser says it is, to stop paying for fake traffic. Nothing is stored in your browser for this, and no address, fingerprint or contents of the page are sent.

**Games.** Your answers and results, and whether you chose to leave an email address in a game — we never send anything to an address left there. A member's result page shows their username.

**Notifications.** If you turn notifications on, your browser gives the site an address at its push service and keys to encrypt notifications with. For each device we keep them — the address and the shared secret encrypted, the public key as it is — with its language, time zone, kind of device and browser, your account if you are signed in, and this browser's identifier while measurement is on; which notifications it gets and whether they are paused; and when it last visited. For each notification we keep what it said and when it was due, sent, shown and opened; a visit that starts from one is recorded as such. How often the site asked about notifications or installing it, and what the answer was, is counted with the kind of device and browser only, nothing about who.

**The installed app.** If you add the site to your home screen or install it as an app, the app records once a day that it was opened — while measurement is on, with your account or this browser's identifier — and a visit that starts in it is recorded as such. On an iPhone, iPad or Mac, Safari can hand the new app a one-time code so that it starts with this browser's identifier, your choices about measurement and the note about cookies, and your language — never your sign-in. The site keeps the code as a hash, and in this browser's session with the site, until it has run out and a later page drops it, or until the session ends; it works once and only on the same kind of device, and runs out after 30 minutes.

**Security and logs.** Our servers keep technical logs of requests — the address, the page asked for, the referring page and the browser — and a security log of suspicious attempts, such as unusual sign-ups. While you are signed in, your session also records your address and browser. Sign-up checks look at how fast a form was filled in, how many sign-ups come from one network and whether an address is a throwaway one. A bot check from Cloudflare (Turnstile) runs on the email sign-up form and on the contact form.

**Messages you send us.** Your name, email address and message from the contact form, delivered to the site's administrators by email.

## Why we use it, and on what basis

- **To run your account and the site** — sign-in, posting, showing your profile and content, notifications: because you asked for the service (performance of a contract).
- **To send the notifications you turned on** — at most one a day: because you allowed them (consent). You can turn them off at any time on the [Notifications](/notifications) page or in your browser's settings.
- **To keep the site safe** — fighting spam, bots, fake accounts and abuse, enforcing our rules, keeping logs: our legitimate interest in a site that works and is safe.
- **To measure and improve the site** — counting visits, learning what brings people and what they do next, testing versions of games, telling people from bots, paying for advertising only for real visits: our legitimate interest in running and growing the site. You can turn measurement off at any time on the [Cookies](/cookies) page.
- **To answer you** — replying to messages and requests: our legitimate interest, or a legal obligation where one applies.
- **To meet legal obligations** — answering lawful requests and keeping records the law requires.

We do not sell your personal data and we do not use it for automated decisions that affect you legally.

## Who else receives it

- **Hosting and backups.** The site runs on its own server; backups of the database and uploaded files are stored with Backblaze.
- **Error monitoring.** When something breaks, Sentry receives a technical report with the page's address (without its query), our internal number for your account and the error — never your name, email address, password or what you typed.
- **Sign-in providers.** Google and Facebook, when you choose to sign in with them. Where the site shows Google's own sign-in button or card, Google's sign-in script runs on that page: Google sees that the page was opened and shows you — only you — the name, email address and picture of your Google account; when you choose to continue, it tells us what a sign-in with Google does.
- **Bot protection.** Cloudflare, through Turnstile on the email sign-up form and the contact form.
- **Content rating.** To tell whether a picture or video is safe for work, the site first checks it on its own server. One that check does not find explicit may then be sent to OpenAI's moderation service — the picture, or a few frames of a video, without your name, account or anything you wrote — which only rates it, and does not keep it to train its models.
- **Push services.** A notification goes to your browser's push service — Google's, Mozilla's, Apple's or Microsoft's — encrypted so that only your browser can read it. The service sees the address it gave your browser, when the notification was sent and how long to keep it for a device that is offline.
- **AI services.** We use AI service providers, such as OpenAI, to detect the language of posts and comments (their text, with links, addresses and names removed) and to translate the site's own pages. They process the text for us and do not keep it to train their models.
- **Advertising networks.** When an ad brought you, we tell the network that its click reached a step — for example that it led to an account — with the network's own click identifier and a value. We never send your name, email address, IP address or account to them.
- **When the law requires it.** To authorities or courts when we must, or to protect people's safety or our rights.

Some of these providers are outside your country, including in the United States. Where the law requires it, transfers rely on appropriate safeguards such as standard contractual clauses.

## How long we keep it

- **Your account and profile:** as long as you have the account.
- **Accounts never confirmed:** removed with everything they did 7 days after sign-up.
- **Posts and comments you delete:** gone from the site at once, removed for good after 21 days. A comment others replied to is kept, unseen, for as long as the replies are, and what was reported until the report is closed.
- **Visit records:** 400 days; their details — the click identifier, the hashed address, the landing page's measurements — 90 days.
- **Server logs:** 14 days; the security log: 30 days; a session's address and browser: until it ends, 2 hours after your last visit.
- **Email addresses left in games:** 365 days.
- **Notifications:** a device's subscription as long as notifications are on, and 400 days after they are turned off or stop working; each notification sent: 400 days.
- **The installed app:** its daily opens: 400 days; a hand-over code: a day after it runs out.
- **Messages to us:** as long as needed to answer them.
- **Reports and moderation records:** as long as needed for moderation and to defend against claims.
- **Backups:** up to 90 days after the data is deleted from the site.

## Deleting your account

You can delete your account in your profile settings at any time. Your name, username, email address, profile, places, sign-in links, follows, saved posts and notifications, the subscriptions of the devices that get notifications and the installed app's opens are deleted or replaced. Your public posts and comments stay, shown as written by a deleted user, unless you delete them first.

## Your rights

Depending on where you live, you may have the right to know what we hold about you and get a copy, to correct it, to have it deleted, to restrict or object to how we use it, to take it elsewhere, and to withdraw consent you gave. Write to us on the [contact page](/contact): we answer within one month. You may also complain to the data protection authority where you live.

## Age

The site is only for adults. You must be at least 18 to use it, and we do not knowingly collect data from anyone younger. If you believe a minor uses the site, tell us and we will remove the account.

## Security

Passwords are stored as one-way hashes, connections are encrypted, and access to personal data is limited to the people who run the site. No system is perfectly secure; if we learn of a breach that affects you, we will tell you as the law requires.

## Changes

We may update this policy. If a change matters, we will say so on the site before it takes effect.
MD,
            ],
        ],
        'cookies' => [
            'en' => [
                'content' => <<<'MD'
Cookies are small files a site stores in your browser. This page lists every cookie and similar storage this site uses, and why. See the [privacy policy](/privacy) for what we do with the data.

## Cookies we set

| Name | What it is for | How long |
|---|---|---|
| Session cookie | Keeps you signed in and remembers your choices as you move between pages | 2 hours after your last visit |
| XSRF-TOKEN | Protects forms against requests made by other sites | As the session |
| remember_web_… | Keeps you signed in when you tick "Remember me" | About 400 days |
| locale | The language you chose | 1 year |
| rg_game_visitor | A random identifier for this browser: counts visits and plays, keeps a game's version the same for you, and tells which link or ad brought you | 1 year; until you close the browser once you turn measurement off |
| rg_cookie_notice | Remembers that you closed the note about cookies on the home page | 1 year |
| rg_measurement | Remembers that you turned measurement off | 1 year |
| rg_content_mode | Which posts the feed shows you, as you chose: all, only those safe for work, or those that are not | 1 year |
| rg_scale_country | Which country's sizes and units questions show you, when you chose one in Sizes and units | 1 year |

All of them are set by this site only, and none is used to follow you on other sites.

On an iPhone, iPad or Mac, the app Safari adds to the home screen or the Dock keeps cookies of its own. When you add it while the site shows how, a one-time code gives it this browser's rg_game_visitor, rg_measurement, rg_cookie_notice and locale, so that it starts where you were — never your sign-in.

## Storage in your browser

The site remembers whether you chose a light or dark theme in your browser's local storage. It stays until you clear it.

Where the site may ask about notifications or offer to install it as an app, it also keeps there the day of your first visit (rg.push.first-day) and until when each of those windows stays quiet after you closed it (rg.push.quiet-until, rg.install.quiet-until); and, until you close the tab, how many votes you cast (rg.push.votes). Once the site is installed as an app on this device, it keeps there that it is (rg.app.installed) and the day the app last said it was opened (rg.app.opened). Once you turn notifications on, the browser runs the site's service worker (/sw.js) to show them. It keeps no copies of pages; when the browser renews its notifications address, it keeps the old and the new address and their keys in its own cache (rg-push) until the site has taken them. The site also keeps the day the browser last told it they still work (rg.push.seen). You can turn them off on the [Notifications](/notifications) page or in your browser's settings.

## Other sites' cookies

On the email sign-up form and the contact form, Cloudflare's bot check (Turnstile) may set or read its own cookies to tell people from bots. Where the site shows Google's own sign-in button or card, Google's sign-in script may read Google's cookies to know whether you are signed in to Google, and sets a cookie named g_state on this site to remember that you closed its sign-in card, for up to about four weeks. Apart from these, the site has no advertising, analytics or social-network scripts that set cookies.

## Your choices

Measurement is on until you turn it off with the switch at the top of this page. Once it is off, this browser keeps its identifier only until you close it, and your visits to the site's pages are not recorded; games still count their plays, and telling people from bots stays on. You can turn it back on the same way.

You can also block or delete cookies in your browser's settings. Without the session cookie you cannot sign in; without the others the site works, but it will not remember your language and will count your visits as new.
MD,
            ],
        ],
        'terms' => [
            'en' => [
                'content' => <<<'MD'
These terms are the agreement between you and the site's operator for using the site. By using it, or by creating an account, you accept them, together with the [community guidelines](/guidelines) and the [privacy policy](/privacy).

## Who may use the site

You must be at least 18 years old and allowed to view adult content where you are. If you are not, do not use the site.

## Your account

Keep your password safe; you are responsible for what is done with your account. Give a real email address you can confirm — accounts never confirmed are removed after 7 days. One person, one account, unless we agree otherwise. You can delete your account at any time in your profile settings.

## What you post

You keep the rights to what you post. By posting, you give the site a worldwide, free licence to store, show, resize, translate and share it on the site and in links to it, for as long as it stays on the site and as long as needed afterwards to remove it everywhere. You promise that you have the right to post it, that everyone shown in it is an adult and agreed to it being posted, and that it follows the [community guidelines](/guidelines).

## Accounts run by the site

Some accounts are run by the site's team, and some of what they post is written with the help of AI tools. They follow the same guidelines as everyone else.

## What is not allowed

Breaking the [community guidelines](/guidelines); breaking the law; using the site to harm, harass, deceive or spam others; collecting other people's data; getting around limits, bans or security measures; using bots or scripts against the site or to fake visits, votes or accounts.

## Moderation

We may remove content and limit, suspend or close accounts that break these terms or the guidelines, or that put the site or others at risk — usually with a reason, unless the law or safety prevents it. You can report content with the report button and ask us about a decision on the [contact page](/contact).

## Copyright

We respect copyright and remove content when its owner asks — see [copyright](/copyright). Accounts that repeatedly post others' work without permission are closed.

## The site as it is

The site is offered as it is and may change, pause or stop. We do our best to keep it working, but we do not promise it will always be available or free of errors. Content posted by members is theirs; we do not check it all and are not responsible for it.

## Liability

As far as the law allows, the operator is not liable for indirect or consequential losses, or for content and conduct of other members. Nothing in these terms limits liability that cannot be limited by law.

## Changes

We may change these terms. If a change matters, we will say so on the site before it takes effect; using the site afterwards means you accept the new terms.

## Contact

Questions about these terms: the [contact page](/contact).
MD,
            ],
        ],
        'guidelines' => [
            'en' => [
                'content' => <<<'MD'
This site is for adults who share and rate pictures. These rules keep it a place people want to be. They are part of the [terms of use](/terms).

## Adults only, and only with consent

- Everyone shown in a picture or video must be an adult — 18 or older.
- Everyone shown must have agreed to it being shared. Never post intimate pictures of someone without their consent, pictures taken in secret, or pictures meant to shame anyone.
- Nothing that sexualises, or even seems to show, a minor. We remove it, close the account and report it to the authorities.

## Not allowed

- Anything illegal where you or the people shown are.
- Violence, threats, harassment, bullying, hate against people for who they are, or encouraging self-harm.
- Other people's personal details: names, addresses, phone numbers, accounts.
- Pretending to be someone else, or a fake account to vote, rate or comment.
- Spam, advertising, scams, links to malware, and votes, ratings or comments bought or made by bots.
- Other people's work you have no right to post — see [copyright](/copyright).

## Be fair

Rate the picture, not the person. Comment as you would want others to comment on your posts. Put posts in the right category and tag them honestly.

## Reporting

If something breaks these rules, use the report button on the post, comment or profile. We look at every report. For copyright, follow [copyright](/copyright).

## What happens when rules are broken

We may hide or remove content, limit what an account can do, or close it — at once for the worst cases. If you think we got it wrong, write to us on the [contact page](/contact).
MD,
            ],
        ],
        'copyright' => [
            'en' => [
                'content' => <<<'MD'
We respect the rights of creators. If something on the site uses your work without your permission, tell us and we will take it down.

## Asking for removal

Write to us on the [contact page](/contact) with a subject about copyright, or use the report button on the post and choose "Copyright". Please include:

1. Who you are and how we can reach you — name and email address.
2. The work you own, or a link to it.
3. The link to each post that uses it.
4. A statement that you believe in good faith the use is not allowed by you, your agent or the law.
5. A statement that what you tell us is accurate and that you own the rights or may act for their owner.
6. Your name typed as a signature.

When a notice is complete, we remove the content: the post and its files stop being available.

## If your post was removed

If you believe a post was removed by mistake, or you have the right to post it, write to us on the [contact page](/contact) with the post's link, why you believe the removal was wrong, and your name and email address. We may pass your answer to the person who asked for the removal.

## Repeat infringers

Accounts that repeatedly post others' work without permission are closed.

## False claims

Ask only for what you own or may act for. A claim made in bad faith may have legal consequences.
MD,
            ],
        ],
        'contact' => [
            'en' => [
                'content' => 'Use the form below to contact the site administration.',
            ],
        ],
    ],
];
