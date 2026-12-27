<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    // Written here, not read from config/static-pages.php, so a later wording there never changes what this migration writes.
    private const string BEFORE = '- **Posts and comments you delete:** removed after 30 days.';

    private const string AFTER = '- **Posts and comments you delete:** gone from the site at once, removed for good after 21 days. A comment others replied to is kept, unseen, for as long as the replies are, and what was reported until the report is closed.';

    /**
     * The English privacy page names the term posts and comments are removed
     * after, now 21 days, wherever it still says it as shipped; a page the
     * project rewrote is left as it is, and the log says what it is to say. The translations stay: they promise
     * the longer term they were written with, and the shorter one keeps it.
     */
    public function up(): void
    {
        // Under the row's lock, as Project settings saves it: an administrator's save during the deploy waits, and is never undone.
        DB::transaction(function (): void {
            $row = DB::table('project_settings')->where('id', 1)->lockForUpdate()->first();
            $pages = is_string($row->static_pages ?? null) ? json_decode($row->static_pages, true) : null;
            $english = $pages['privacy']['en']['content'] ?? null;

            if (! is_string($english) || str_contains($english, self::AFTER)) {
                return;
            }

            if (! str_contains($english, self::BEFORE)) {
                Log::warning('The project rewrote the line of its privacy page that says how soon deleted posts and comments are removed. It is 21 days now: say so in Project settings.', ['shipped' => self::AFTER]);

                return;
            }

            $pages['privacy']['en']['content'] = str_replace(self::BEFORE, self::AFTER, $english);
            DB::table('project_settings')->where('id', 1)->update(['static_pages' => json_encode($pages, JSON_UNESCAPED_UNICODE)]);
        });
    }

    public function down(): void
    {
        // The page is the project's from here on: nothing to put back.
    }
};
