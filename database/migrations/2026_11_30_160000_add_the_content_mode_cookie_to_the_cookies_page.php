<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The row the cookies page's table has before it, in the text the repository ships. */
    private const string AFTER = '| rg_measurement | Remembers that you turned measurement off | 1 year |';

    /**
     * The cookies page lists the cookie that keeps a visitor's content mode
     * (config/static-pages.php): the project's English page gets the row after
     * the measurement one, wherever that row is as shipped, and loses its
     * content's translations, which Translation Center then shows as missing.
     * A page that already has it, or that the project rewrote without that
     * row, is left as it is.
     */
    public function up(): void
    {
        $row = DB::table('project_settings')->find(1);
        $pages = is_string($row->static_pages ?? null) ? json_decode($row->static_pages, true) : null;
        $english = is_array($pages) ? ($pages['cookies']['en']['content'] ?? null) : null;
        $line = self::line();

        if (! is_string($english) || $line === null || str_contains($english, $line) || ! str_contains($english, self::AFTER)) {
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

    /** The content mode cookie's row, as the repository ships it. */
    private static function line(): ?string
    {
        foreach (explode("\n", (string) config('static-pages.defaults.cookies.en.content')) as $shipped) {
            if (str_starts_with($shipped, '| rg_content_mode |')) {
                return $shipped;
            }
        }

        return null;
    }
};
