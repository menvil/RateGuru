<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The row the cookies page's table has before it, in the text the repository ships. */
    private const string AFTER = '| rg_content_mode | Which posts the feed shows you, as you chose: all, only those safe for work, or those that are not | 1 year |';

    /**
     * The row itself, as it was shipped with this migration: written here,
     * not read from config/static-pages.php, so a later wording there never
     * changes what this migration adds.
     */
    private const string LINE = '| rg_scale_country | Which country\'s sizes and units questions show you, when you chose one in Sizes and units | 1 year |';

    /**
     * The cookies page lists the cookie that keeps a visitor's Sizes and
     * units (config/static-pages.php): the project's English page gets the row
     * after the content mode one, wherever that row is as shipped, and loses
     * its content's translations, which Translation Center then shows as
     * missing. A page that already has a row for it, in its own words or
     * not, or that the project rewrote without that row, is left as it is.
     */
    public function up(): void
    {
        $row = DB::table('project_settings')->find(1);
        $pages = is_string($row->static_pages ?? null) ? json_decode($row->static_pages, true) : null;
        $english = is_array($pages) ? ($pages['cookies']['en']['content'] ?? null) : null;
        $line = self::LINE;

        // A page that has a row for the cookie, in whatever words, keeps it.
        if (! is_string($english) || preg_match('/^[ \t]*\|\s*rg_scale_country\s*\|/m', $english) === 1 || ! str_contains($english, self::AFTER)) {
            return;
        }

        foreach ($pages['cookies'] as $locale => $fields) {
            if (is_array($fields)) {
                unset($pages['cookies'][$locale]['content']);
            }
        }

        $pages['cookies']['en']['content'] = str_replace(self::AFTER, self::AFTER."\n".$line, $english);

        DB::table('project_settings')->where('id', 1)->update(['static_pages' => json_encode($pages, JSON_UNESCAPED_UNICODE)]);
    }

    public function down(): void
    {
        // The pages are the project's from here on: nothing to put back.
    }
};
