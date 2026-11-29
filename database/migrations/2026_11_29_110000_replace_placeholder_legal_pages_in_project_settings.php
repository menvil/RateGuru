<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The placeholders a project was seeded with before the site had its
     * pages written: a page whose English content is still exactly one gets
     * the content the repository ships now (config/static-pages.php), and
     * loses the translations of that content, which Translation Center then
     * shows as missing. Its title and the title's translations stay — the
     * titles did not change — and a page the project wrote itself is left as
     * it is.
     *
     * @var array<string, string> each page's placeholder content, as it was seeded
     */
    private const array PLACEHOLDERS = [
        'about' => 'This is a community for publishing posts, comparing opinions, and discovering how other people rate the things that interest them. This placeholder can be replaced by an administrator.',
        'privacy' => 'The privacy policy is being prepared. An administrator can replace this temporary text with the approved policy for every supported language.',
        'terms' => 'The terms of use are being prepared. An administrator can replace this temporary text with the approved terms for every supported language.',
    ];

    public function up(): void
    {
        $row = DB::table('project_settings')->find(1);

        if ($row === null || ! is_string($row->static_pages ?? null)) {
            return;
        }

        $pages = json_decode($row->static_pages, true);

        if (! is_array($pages)) {
            return;
        }

        $changed = false;

        foreach (self::PLACEHOLDERS as $page => $placeholder) {
            $english = $pages[$page]['en'] ?? null;
            $written = config("static-pages.defaults.{$page}.en");

            if (! is_array($english) || ($english['content'] ?? null) !== $placeholder || ! is_array($written)) {
                continue;
            }

            foreach ($pages[$page] as $locale => $fields) {
                if (is_array($fields)) {
                    unset($pages[$page][$locale]['content']);
                }
            }

            $pages[$page]['en']['content'] = $written['content'];
            $changed = true;
        }

        if ($changed) {
            DB::table('project_settings')->where('id', 1)->update(['static_pages' => json_encode($pages, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        // The pages are the project's from here on: nothing to put back.
    }
};
