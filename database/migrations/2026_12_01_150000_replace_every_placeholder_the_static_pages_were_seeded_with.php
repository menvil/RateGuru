<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Every English placeholder a page was ever seeded with, by page. Some
     * name the generic brand: they come from before the site name came from
     * the project's settings. The rest name no site and come from after.
     *
     * The replacement of the written pages knew only the second kind. A
     * project seeded earlier, as every running one was, kept "The RateGuru
     * privacy policy is being prepared".
     *
     * @var array<string, list<string>>
     */
    private const array PLACEHOLDER_CONTENT = [
        'about' => [
            'RateGuru is a community for publishing posts, comparing opinions, and discovering how other people rate the things that interest them. This placeholder can be replaced by an administrator.',
            'This is a community for publishing posts, comparing opinions, and discovering how other people rate the things that interest them. This placeholder can be replaced by an administrator.',
        ],
        'privacy' => [
            'This is a placeholder for the RateGuru privacy policy. An administrator can replace it with the complete policy for every supported language.',
            'The RateGuru privacy policy is being prepared. An administrator can replace this temporary text with the approved policy for every supported language.',
            'The privacy policy is being prepared. An administrator can replace this temporary text with the approved policy for every supported language.',
        ],
        'terms' => [
            'This is a placeholder for the RateGuru terms of use. An administrator can replace it with the complete terms for every supported language.',
            'The RateGuru terms of use are being prepared. An administrator can replace this temporary text with the approved terms for every supported language.',
            'The terms of use are being prepared. An administrator can replace this temporary text with the approved terms for every supported language.',
        ],
        'contact' => [
            'Contact information will be published here soon. An administrator can replace this placeholder for every supported language.',
            'Use the form below to contact the RateGuru administration.',
        ],
    ];

    /**
     * The English titles a page was seeded with that named the generic brand.
     * Replaced only on a page whose content is still a placeholder: a project
     * named RateGuru may keep the title above a page it wrote.
     *
     * @var array<string, list<string>>
     */
    private const array PLACEHOLDER_TITLES = [
        'about' => ['About RateGuru'],
    ];

    /**
     * The title each of those got, as it was shipped with this migration:
     * written here, because config/static-pages.php no longer ships titles —
     * a page's title became application text (`ui.page_titles`) and the
     * stored one is no longer read.
     *
     * @var array<string, string>
     */
    private const array SHIPPED_TITLES = [
        'about' => 'About us',
    ];

    /**
     * A page whose English content is still one of the placeholders gets the
     * content the repository ships now (config/static-pages.php). The same
     * page's seeded brand title gets the title shipped with this migration.
     *
     * Each replaced field's translations go with it, and Translation Center
     * then shows them as missing. A language left with nothing is removed.
     * Anything the project wrote itself is left as it is.
     *
     * The pages a project never had, such as Cookies, Guidelines and
     * Copyright on one seeded before them, are not this migration's. Every
     * deploy runs rateguru:translations:backfill after the migrations, and it
     * adds a page's missing English and keeps its translations.
     *
     * Read and written under the row's lock, so a settings save made by the
     * release still serving is never overwritten with a stale copy.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            $row = DB::table('project_settings')->where('id', 1)->lockForUpdate()->first();

            if ($row === null || ! is_string($row->static_pages ?? null)) {
                return;
            }

            $pages = json_decode($row->static_pages, true);

            if (! is_array($pages) || array_is_list($pages)) {
                return;
            }

            $changed = false;

            foreach (self::PLACEHOLDER_CONTENT as $page => $placeholders) {
                $english = is_array($pages[$page] ?? null) && is_array($pages[$page]['en'] ?? null) ? $pages[$page]['en'] : null;
                $written = config("static-pages.defaults.{$page}.en");

                if ($english === null || ! in_array($english['content'] ?? null, $placeholders, true) || ! is_array($written)) {
                    continue;
                }

                $fields = ['content'];

                if (in_array($english['title'] ?? null, self::PLACEHOLDER_TITLES[$page] ?? [], true)) {
                    $fields[] = 'title';
                }

                foreach ($fields as $field) {
                    foreach ($pages[$page] as $locale => $values) {
                        if (is_array($values)) {
                            unset($pages[$page][$locale][$field]);
                        }
                    }

                    $pages[$page]['en'][$field] = $field === 'title' ? self::SHIPPED_TITLES[$page] : $written[$field];
                }

                $pages[$page] = array_filter($pages[$page], fn (mixed $values): bool => ! is_array($values) || $values !== []);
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
