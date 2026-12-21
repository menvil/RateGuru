<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /** The longest page Project settings saves when this migration was written (ProjectTranslationCatalog). */
    private const int EDITOR_LIMIT = 20000;

    /**
     * Each page's lines as the repository shipped them before, whole, and what
     * takes their place — written here, not read from config/static-pages.php, so a
     * later wording there never changes what this migration writes.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    private const array LINES = [
        'privacy' => [
            [
                '**Games.** Your answers and results, and whether you chose to leave an email address in a game — we never send anything to an address left there. A member\'s result page shows their username.',
                '**Games.** Your answers and results, and whether you chose to leave an email address in a game — we never send anything to an address left there. A member\'s result page shows their username.'."\n".''."\n".'**Notifications.** If you turn notifications on, your browser gives the site an address at its push service and keys to encrypt notifications with. For each device we keep them — the address and the shared secret encrypted, the public key as it is — with its language, time zone, kind of device and browser, your account if you are signed in, and this browser\'s identifier while measurement is on; which notifications it gets and whether they are paused; and when it last visited. For each notification we keep what it said and when it was due, sent, shown and opened; a visit that starts from one is recorded as such. How often the site asked about notifications or installing it, and what the answer was, is counted with the kind of device and browser only, nothing about who.'."\n".''."\n".'**The installed app.** If you add the site to your home screen or install it as an app, the app records once a day that it was opened — while measurement is on, with your account or this browser\'s identifier — and a visit that starts in it is recorded as such. On an iPhone, iPad or Mac, Safari can hand the new app a one-time code so that it starts with this browser\'s identifier, your choices about measurement and the note about cookies, and your language — never your sign-in. The site keeps the code as a hash, and in this browser\'s session with the site, until it has run out and a later page drops it, or until the session ends; it works once and only on the same kind of device, and runs out after 30 minutes.',
            ],
            [
                '- **To run your account and the site** — sign-in, posting, showing your profile and content, notifications: because you asked for the service (performance of a contract).',
                '- **To run your account and the site** — sign-in, posting, showing your profile and content, notifications: because you asked for the service (performance of a contract).'."\n".'- **To send the notifications you turned on** — at most one a day: because you allowed them (consent). You can turn them off at any time on the [Notifications](/notifications) page or in your browser\'s settings.',
            ],
            [
                '- **Content rating.** To tell whether a picture or video is safe for work, the site first checks it on its own server. One that check does not find explicit may then be sent to OpenAI\'s moderation service — the picture, or a few frames of a video, without your name, account or anything you wrote — which only rates it, and does not keep it to train its models.',
                '- **Content rating.** To tell whether a picture or video is safe for work, the site first checks it on its own server. One that check does not find explicit may then be sent to OpenAI\'s moderation service — the picture, or a few frames of a video, without your name, account or anything you wrote — which only rates it, and does not keep it to train its models.'."\n".'- **Push services.** A notification goes to your browser\'s push service — Google\'s, Mozilla\'s, Apple\'s or Microsoft\'s — encrypted so that only your browser can read it. The service sees the address it gave your browser, when the notification was sent and how long to keep it for a device that is offline.',
            ],
            [
                '- **Email addresses left in games:** 365 days.',
                '- **Email addresses left in games:** 365 days.'."\n".'- **Notifications:** a device\'s subscription as long as notifications are on, and 400 days after they are turned off or stop working; each notification sent: 400 days.'."\n".'- **The installed app:** its daily opens: 400 days; a hand-over code: a day after it runs out.',
            ],
            [
                'You can delete your account in your profile settings at any time. Your name, username, email address, profile, places, sign-in links, follows, saved posts and notifications are deleted or replaced. Your public posts and comments stay, shown as written by a deleted user, unless you delete them first.',
                'You can delete your account in your profile settings at any time. Your name, username, email address, profile, places, sign-in links, follows, saved posts and notifications, the subscriptions of the devices that get notifications and the installed app\'s opens are deleted or replaced. Your public posts and comments stay, shown as written by a deleted user, unless you delete them first.',
            ],
        ],
        'cookies' => [
            [
                'The site remembers whether you chose a light or dark theme in your browser\'s local storage. It stays until you clear it.',
                'The site remembers whether you chose a light or dark theme in your browser\'s local storage. It stays until you clear it.'."\n".''."\n".'Where the site may ask about notifications or offer to install it as an app, it also keeps there the day of your first visit (rg.push.first-day) and until when each of those windows stays quiet after you closed it (rg.push.quiet-until, rg.install.quiet-until); and, until you close the tab, how many votes you cast (rg.push.votes). Once the site is installed as an app on this device, it keeps there that it is (rg.app.installed) and the day the app last said it was opened (rg.app.opened). Once you turn notifications on, the browser runs the site\'s service worker (/sw.js) to show them. It keeps no copies of pages; when the browser renews its notifications address, it keeps the old and the new address and their keys in its own cache (rg-push) until the site has taken them. The site also keeps the day the browser last told it they still work (rg.push.seen). You can turn them off on the [Notifications](/notifications) page or in your browser\'s settings.',
            ],
            [
                'All of them are set by this site only, and none is used to follow you on other sites.',
                'All of them are set by this site only, and none is used to follow you on other sites.'."\n".''."\n".'On an iPhone, iPad or Mac, the app Safari adds to the home screen or the Dock keeps cookies of its own. When you add it while the site shows how, a one-time code gives it this browser\'s rg_game_visitor, rg_measurement, rg_cookie_notice and locale, so that it starts where you were — never your sign-in.',
            ],
        ],
    ];

    /**
     * The privacy policy and the cookies page describe notifications and the
     * installed app (docs/admin/notifications.md): what is kept for them, why,
     * who else receives it, for how long, and what they keep in the browser.
     * The project's English page gets each line in place of the one it
     * extends, wherever that line is as shipped — the whole line, so one the
     * project added to is left as it is too — and a page that changed loses
     * its content's translations, which Translation Center then shows as
     * missing. A line the page says already, or that the project rewrote, is
     * left as it is.
     */
    public function up(): void
    {
        $missing = [];

        // Under the row's lock, as Project settings saves it: an administrator's save during the deploy waits, and is never undone.
        DB::transaction(function () use (&$missing): void {
            $row = DB::table('project_settings')->where('id', 1)->lockForUpdate()->first();
            $pages = is_string($row->static_pages ?? null) ? json_decode($row->static_pages, true) : null;

            if (! is_array($pages)) {
                return;
            }

            $changed = false;

            foreach (self::LINES as $page => $lines) {
                $english = $pages[$page]['en']['content'] ?? null;

                if (! is_string($english)) {
                    continue;
                }

                $written = $english;
                $added = [];

                foreach ($lines as [$before, $after]) {
                    // The whole line, as an editor may have saved the page's lines ending in \r\n.
                    $line = '/^'.preg_quote($before, '/').'(?=\r?$)/m';

                    if (str_contains(str_replace("\r\n", "\n", $written), $after)) {
                        continue;
                    }

                    if (preg_match_all($line, $written) === 1) {
                        $written = (string) preg_replace_callback($line, fn (): string => $after, $written, 1);
                        $added[] = [$before, $after];
                    } else {
                        // The project rewrote the line this extends: its text stays, and the deploy's output and log say what to add by hand.
                        $missing[] = self::place($page, $before, $after, 'rewritten');
                    }
                }

                if ($written === $english) {
                    continue;
                }

                // Project settings saves no page longer than its editor takes, and checks every page on each save: a
                // page grown past it would stop the whole form saving. It stays as it was, and each line is said instead.
                if (mb_strlen($written) > self::EDITOR_LIMIT) {
                    foreach ($added as [$before, $after]) {
                        $missing[] = self::place($page, $before, $after, 'too_long');
                    }

                    continue;
                }

                foreach ($pages[$page] as $locale => $fields) {
                    if (is_array($fields)) {
                        unset($pages[$page][$locale]['content']);
                    }
                }

                $pages[$page]['en']['content'] = $written;
                $changed = true;
            }

            if ($changed) {
                DB::table('project_settings')->where('id', 1)->update(['static_pages' => json_encode($pages, JSON_UNESCAPED_UNICODE)]);
            }
        });

        foreach ($missing as $place) {
            $fix = match (true) {
                $place['reason'] === 'too_long' => 'The page would grow past the '.number_format(self::EDITOR_LIMIT).' characters Project settings saves, so nothing was added to it: shorten the page, then make this change in Project settings and translate the page again (docs/admin/notifications.md).',
                $place['how'] === 'add after' => 'The project rewrote this line, so the text was not added after it: write it in after the line in Project settings, then translate the page again (docs/admin/notifications.md).',
                default => 'The project rewrote this line, so it was not replaced: the text is the shipped line with words added inside it; add those words to the project\'s own line in Project settings, then translate the page again (docs/admin/notifications.md).',
            };
            Log::warning('legal_pages.notifications_text_missing', [...$place, 'fix' => $fix]);

            // In the deploy's own output too: the log alone is read only by someone looking for it.
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                fwrite(STDERR, "WARNING: the {$place['page']} page, {$place['how']} \"{$place['line']}…\": {$fix}\n{$place['text']}\n\n");
            }
        }
    }

    /**
     * Where a line was left out, and why: the project rewrote the line it
     * extends, or the page would grow too long.
     *
     * @return array{page: string, line: string, how: string, text: string, reason: string}
     */
    private static function place(string $page, string $before, string $after, string $reason): array
    {
        // The text to write in: what follows the line, or the line itself where it is replaced.
        $adds = str_starts_with($after, $before);

        return ['page' => $page, 'line' => mb_substr($before, 0, 80), 'how' => $adds ? 'add after' : 'replace with', 'text' => $adds ? trim(substr($after, strlen($before))) : $after, 'reason' => $reason];
    }

    public function down(): void
    {
        // The pages are the project's from here on: nothing to put back.
    }
};
