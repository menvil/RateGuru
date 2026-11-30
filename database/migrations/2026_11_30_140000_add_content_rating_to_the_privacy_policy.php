<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The line the privacy policy's providers list ends with before it, in the text the repository ships. */
    private const string AFTER = '- **Bot protection.** Cloudflare, through Turnstile on the email sign-up form.';

    /**
     * The privacy policy names the content rating that may send a picture to
     * OpenAI (config/static-pages.php). The project's English policy gets the
     * line after the bot protection one, wherever the project left that line
     * as shipped, and loses its content's translations, which Translation
     * Center then shows as missing. A policy that already has it, or that the
     * project rewrote without that line, is left as it is.
     */
    public function up(): void
    {
        $row = DB::table('project_settings')->find(1);
        $pages = is_string($row->static_pages ?? null) ? json_decode($row->static_pages, true) : null;
        $english = is_array($pages) ? ($pages['privacy']['en']['content'] ?? null) : null;
        $line = self::line();

        if (! is_string($english) || $line === null || str_contains($english, $line) || ! str_contains($english, self::AFTER)) {
            return;
        }

        foreach ($pages['privacy'] as $locale => $fields) {
            if (is_array($fields)) {
                unset($pages['privacy'][$locale]['content']);
            }
        }

        $pages['privacy']['en']['content'] = str_replace(self::AFTER, self::AFTER."\n".$line, $english);

        DB::table('project_settings')->where('id', 1)->update(['static_pages' => json_encode($pages, JSON_UNESCAPED_UNICODE)]);
    }

    public function down(): void
    {
        // The pages are the project's from here on: nothing to put back.
    }

    /** The content rating line, as the repository ships it. */
    private static function line(): ?string
    {
        foreach (explode("\n", (string) config('static-pages.defaults.privacy.en.content')) as $shipped) {
            if (str_starts_with($shipped, '- **Content rating.**')) {
                return $shipped;
            }
        }

        return null;
    }
};
