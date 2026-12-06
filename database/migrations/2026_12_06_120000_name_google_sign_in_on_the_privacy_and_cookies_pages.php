<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Each page's line as the repository shipped it before, and the line that
     * names Google's own sign-in button in its place — written here, not read
     * from config/static-pages.php, so a later wording there never changes what
     * this migration writes.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const array LINES = [
        'privacy' => [
            '- **Sign-in providers.** Google and Facebook, when you choose to sign in with them.',
            '- **Sign-in providers.** Google and Facebook, when you choose to sign in with them. Where the site shows Google\'s own sign-in button or card, Google\'s sign-in script runs on that page: Google sees that the page was opened and shows you — only you — the name, email address and picture of your Google account; when you choose to continue, it tells us what a sign-in with Google does.',
        ],
        'cookies' => [
            'On the email sign-up form, Cloudflare\'s bot check (Turnstile) may set or read its own cookies to tell people from bots. The site has no advertising, analytics or social-network scripts that set cookies.',
            'On the email sign-up form, Cloudflare\'s bot check (Turnstile) may set or read its own cookies to tell people from bots. Where the site shows Google\'s own sign-in button or card, Google\'s sign-in script may read Google\'s cookies to know whether you are signed in to Google, and sets a cookie named g_state on this site to remember that you closed its sign-in card, for up to about four weeks. Apart from these, the site has no advertising, analytics or social-network scripts that set cookies.',
        ],
    ];

    /**
     * The privacy policy and the cookies page name Google's own sign-in button
     * and card (GoogleSignInButton): the project's English page gets the line
     * in place of the one it replaces, wherever that line is as shipped, and
     * loses its content's translations, which Translation Center then shows as
     * missing. A page that says it already, or that the project rewrote
     * without that line, is left as it is.
     */
    public function up(): void
    {
        // Under the row's lock, as Project settings saves it: an administrator's save during the deploy waits, and is never undone.
        DB::transaction(function (): void {
            $row = DB::table('project_settings')->where('id', 1)->lockForUpdate()->first();
            $pages = is_string($row->static_pages ?? null) ? json_decode($row->static_pages, true) : null;

            if (! is_array($pages)) {
                return;
            }

            $changed = false;

            foreach (self::LINES as $page => [$before, $after]) {
                $english = $pages[$page]['en']['content'] ?? null;

                if (! is_string($english) || str_contains($english, $after) || ! str_contains($english, $before)) {
                    continue;
                }

                foreach ($pages[$page] as $locale => $fields) {
                    if (is_array($fields)) {
                        unset($pages[$page][$locale]['content']);
                    }
                }

                $pages[$page]['en']['content'] = str_replace($before, $after, $english);
                $changed = true;
            }

            if ($changed) {
                DB::table('project_settings')->where('id', 1)->update(['static_pages' => json_encode($pages, JSON_UNESCAPED_UNICODE)]);
            }
        });
    }

    public function down(): void
    {
        // The pages are the project's from here on: nothing to put back.
    }
};
