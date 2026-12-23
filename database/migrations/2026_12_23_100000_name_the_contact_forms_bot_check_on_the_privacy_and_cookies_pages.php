<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * What each page said of Cloudflare's bot check as the repository shipped
     * it, and the same naming the contact form too — written here, not read
     * from config/static-pages.php, so a later wording there never changes
     * what this migration writes.
     *
     * @var array<string, array<string, string>>
     */
    private const array WORDS = [
        'privacy' => [
            'A bot check from Cloudflare (Turnstile) runs on the email sign-up form.' => 'A bot check from Cloudflare (Turnstile) runs on the email sign-up form and on the contact form.',
            '- **Bot protection.** Cloudflare, through Turnstile on the email sign-up form.' => '- **Bot protection.** Cloudflare, through Turnstile on the email sign-up form and the contact form.',
        ],
        'cookies' => [
            'On the email sign-up form, Cloudflare\'s bot check (Turnstile) may set' => 'On the email sign-up form and the contact form, Cloudflare\'s bot check (Turnstile) may set',
        ],
    ];

    /**
     * The project's English pages name the contact form beside the sign-up
     * form, wherever they still say it as shipped; a page the project rewrote
     * is left as it is. The translations stay: a few words short of the
     * English, they still say what the check is and whose, and a visitor is
     * better served by that than by the whole page in English.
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

            $before = $pages;

            foreach (self::WORDS as $page => $words) {
                if (is_string($pages[$page]['en']['content'] ?? null)) {
                    $pages[$page]['en']['content'] = strtr($pages[$page]['en']['content'], $words);
                }
            }

            if ($pages !== $before) {
                DB::table('project_settings')->where('id', 1)->update(['static_pages' => json_encode($pages, JSON_UNESCAPED_UNICODE)]);
            }
        });
    }

    public function down(): void
    {
        // The pages are the project's from here on: nothing to put back.
    }
};
