<?php

namespace App\Support\Settings;

use App\Models\ProjectSettings;
use App\Support\Languages\LanguageRankingSettings;
use App\Support\Votes\GuestVoteSettings;

/**
 * The project settings as the database holds them — the one source a running
 * project reads. Repository config (config/project_presets.php,
 * config/static-pages.php), English alone, only seeds a project that has no
 * settings row yet (defaults()) and gives the backfill a built-in page's
 * missing English; it is never a fallback for what the row says, so editing
 * it in a later release never changes an existing project's content.
 */
class ProjectSettingsManager
{
    private const DEFAULTS = [
        'site_name' => 'RateGuru',
        'site_name_translations' => null,
        'site_tagline' => 'Rate anything',
        'site_tagline_translations' => null,
        'site_description' => null,
        'site_description_translations' => null,
        'object_singular_name' => 'post',
        'object_singular_name_translations' => null,
        'object_plural_name' => 'posts',
        'object_plural_name_translations' => null,
        'upload_cta_label' => 'Upload post',
        'upload_cta_label_translations' => null,
        'feed_title' => 'Latest posts',
        'feed_title_translations' => null,
        'enabled_locales' => null,
        'default_theme' => 'system',
        'default_sort' => 'hot',
        'active_preset_key' => 'generic',
        'feature_flags' => [
            'show_comments' => true,
            'show_share_buttons' => true,
            'show_vote_breakdown' => true,
            'show_follow_buttons' => true,
            'post_detail_overlay_mode' => false,
            'show_saved_posts' => false,
            'allow_user_uploads' => true,
            'allow_guest_viewing' => true,
            'allow_url_imports' => true,
            // A guest's vote, rating or comment vote opens sign-up instead of sign-in for a browser no account has used,
            // for the owner to try which brings more accounts (OpensAuthModal::askGuestToAuthenticate).
            'guest_actions_open_sign_up' => false,
            // Google's own sign-in button in place of the site's link, signing in over the page (GoogleSignInButton): off
            // until an administrator, the site listed in the Google client's JavaScript origins, switches it on.
            'google_one_tap' => false,
            // Content Studio's executor: off on every installation until it
            // is switched on deliberately, by an administrator, from the
            // Action queue (SwitchStudioExecutionAction).
            'content_studio_execution_enabled' => false,
            // Growth → Games for visitors: off on every installation until an
            // administrator switches it on, so a game can be prepared,
            // published and previewed before anyone reaches it.
            'allow_games' => false,
            // Engagement on the site — a member's level by their name, their journey, a new level's moment: off on
            // every installation until an administrator switches it on (docs/architecture/engagement.md). Engagement
            // records and counts all the while; nobody sees it before.
            'allow_engagement' => false,
            // The IP address a member signed up from and the one their latest visit started from, beside the
            // country, the city and the hash always kept (RecordMemberPlaceAction): off until an administrator, the
            // privacy page saying so first, switches it on.
            'keep_ip_addresses' => false,
            // A feed's videos start by themselves, muted, while most of one is on screen: off until an
            // administrator switches it on — a video starts only from its play button, and nothing is fetched before.
            'autoplay_feed_videos' => false,
            // The feed goes on by itself as someone nears its end (PostFeed::more()), rather than by numbered pages.
            'endless_feed' => true,
            // A post card's votes in its bottom row beside comments and sharing, the post across the card's whole width,
            // as under a post on its page, rather than upright at its side: off until an administrator switches it on.
            'feed_votes_under_post' => false,
            // Language editions — the site at `/de/…` for each offered language besides English, its links keeping the
            // prefix (LanguagePrefix): off until an administrator switches it on. Off, a prefixed address leads to the
            // plain one and no link carries a prefix.
            'language_editions' => false,
            // Pages told of a new notice the moment it happens (LiveUpdates): off until an administrator switches it on,
            // the host's service there to connect to (infrastructure/runbooks/live-updates.md).
            'live_updates' => false,
        ],
        // How the feed and the threads put the viewer's language first: LanguageRankingSettings::DEFAULTS, read
        // under what the row holds as the flags are, so a key added later reaches every installation.
        'language_ranking' => LanguageRankingSettings::DEFAULTS,
        // Whether guests vote and how their waiting votes are shown: GuestVoteSettings::DEFAULTS, read the same way.
        'guest_votes' => GuestVoteSettings::DEFAULTS,
        // The sites a link may not be imported from (BlockedImportDomains): none until an administrator names one.
        'blocked_import_domains' => [],
        // What the site is, at the head of Content Studio's generation instructions (StudioProjectProfile): none until
        // an administrator writes it, a neutral line standing in.
        'content_studio_profile' => null,
        // Where pictures and video are served from (docs/architecture/media.md, "The media address"): the disk's own
        // address until an administrator names another.
        'media_url' => null,
        'media_store' => null,
        // Where the pages' scripts, styles and fonts are served from (docs/architecture/static-files.md).
        'static_url' => null,
    ];

    private ?ResolvedProjectSettings $resolved = null;

    public function current(): ResolvedProjectSettings
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $defaults = $this->defaults();
        $row = ProjectSettings::find(1);

        $data = $row
            ? array_merge($defaults, $row->toArray(), [
                'feature_flags' => array_merge(
                    self::DEFAULTS['feature_flags'],
                    $row->feature_flags ?? []
                ),
                'sign_in_providers' => $row->sign_in_providers ?? [],
                'language_ranking' => array_merge(
                    self::DEFAULTS['language_ranking'],
                    is_array($row->language_ranking) ? $row->language_ranking : []
                ),
                'guest_votes' => array_merge(
                    self::DEFAULTS['guest_votes'],
                    is_array($row->guest_votes) ? $row->guest_votes : []
                ),
                // The row's pages only: a page or a language the row does not
                // have is not borrowed from config.
                'static_pages' => is_array($row->static_pages) ? $row->static_pages : [],
                'blocked_import_domains' => is_array($row->blocked_import_domains) ? $row->blocked_import_domains : [],
            ])
            : $defaults;

        return $this->resolved = new ResolvedProjectSettings($data);
    }

    /**
     * The bootstrap: what an installation without a settings row runs on, as
     * the columns of that row. Every writer that has to create the row starts
     * from it, so a new project gets one set of initial values — including a
     * copy of every static page's content in every language the repository
     * ships, which the project owns from then on. A page's title is not among
     * them: it is application text (`ui.page_titles`).
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return array_merge(self::DEFAULTS, [
            'static_pages' => config('static-pages.defaults', []),
        ]);
    }

    /**
     * The settings row, locked for writing, created from the bootstrap if an
     * installation does not have one yet.
     *
     * MUST be called inside the caller's transaction: the lock it takes is held
     * until that transaction ends, and the create-then-lock sequence below is
     * only race-free under one.
     *
     * Two steps rather than one, because PostgreSQL locks no row that does not
     * exist: two first saves both saw null and both inserted id 1, and one of
     * them failed on the duplicate key. firstOrCreate settles which one creates
     * it — Eloquent catches the unique violation and re-reads — and the lock is
     * then taken on a row that is really there.
     *
     * Lives here rather than in each writer because there were two copies of it,
     * and a bootstrap that differs between the writers that use it would give a
     * new project different initial values depending on which page was opened
     * first.
     */
    public function lockedRow(): ProjectSettings
    {
        $row = ProjectSettings::query()->lockForUpdate()->find(1);

        if ($row !== null) {
            return $row;
        }

        ProjectSettings::unguarded(fn () => ProjectSettings::query()->firstOrCreate(
            ['id' => 1],
            $this->defaults(),
        ));

        return ProjectSettings::query()->lockForUpdate()->findOrFail(1);
    }

    public function featureEnabled(string $key): bool
    {
        return $this->current()->featureFlag($key);
    }

    public function flush(): void
    {
        $this->resolved = null;
    }
}
