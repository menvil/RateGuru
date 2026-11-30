<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The line the privacy policy's providers list ends with before it, in the text the repository ships. */
    private const string AFTER = '- **Bot protection.** Cloudflare, through Turnstile on the email sign-up form.';

    /**
     * The line itself, as it was shipped with this migration: written here,
     * not read from config/static-pages.php, so a later wording there never
     * changes what this migration adds.
     */
    private const string LINE = '- **Content rating.** To tell whether a picture or video is safe for work, the site first checks it on its own server. One that check does not find explicit may then be sent to OpenAI\'s moderation service — the picture, or a few frames of a video, without your name, account or anything you wrote — which only rates it, and does not keep it to train its models.';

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
        $line = self::LINE;

        if (! is_string($english) || str_contains($english, $line) || ! str_contains($english, self::AFTER)) {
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
};
