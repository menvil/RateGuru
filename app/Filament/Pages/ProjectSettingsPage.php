<?php

namespace App\Filament\Pages;

use App\Actions\Settings\SaveProjectSettingsAction;
use App\Enums\MediaStoreProvider;
use App\Enums\SocialProvider;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\ContentTranslationStatus;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Queries\Languages\LanguageStatusQuery;
use App\Queries\SocialProvidersInUseQuery;
use App\Services\Media\MediaAddressLeads;
use App\Services\Media\MediaAddressProbe;
use App\Services\Media\MediaCdn;
use App\Services\Settings\ProjectPresetStatusService;
use App\Support\Assets\StaticAddressProbe;
use App\Support\Auth\SocialProviderAvailability;
use App\Support\Import\BlockedImportDomains;
use App\Support\Languages\LanguageRankingSettings;
use App\Support\Settings\HostAddress;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\StudioAi\StudioProjectProfile;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\ProjectTranslationUnit;
use App\Support\Translations\TranslatableField;
use App\Support\Votes\GuestVoteSettings;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * The project's own settings, drawn entirely in Admin v2: its identity and
 * the names of what people post, the defaults, the feature flags, the
 * sign-in providers and the static pages, one tab at a time, all saved
 * together from the top bar (NAV-02).
 *
 * Everything here is English: the translations are Translation Center's,
 * so the page keeps none, and saving it never writes one back
 * (SaveProjectSettingsAction refuses them). Each card says which offered
 * languages miss what, and leads to Translation Center.
 *
 * The installation preset is shown, never applied: presets are applied once
 * from the server. What differs from it is listed, and a value can be put
 * back to the preset's in the draft.
 *
 * The draft is `data`; `saved` is what the server last saved, for the
 * browser to count unsaved changes. Switching uploads, guest viewing or a
 * sign-in provider off asks first, as the change locks people out.
 */
final class ProjectSettingsPage extends Page
{
    /** The tabs in order; the first is the default. */
    public const TABS = [
        'identity' => 'Site identity',
        'labels' => 'Object labels',
        'defaults' => 'Defaults',
        'features' => 'Feature flags',
        'providers' => 'Sign-in providers',
        'languages' => 'Language ranking',
        'guest_votes' => 'Guest votes',
        'media' => 'Media',
        'pages' => 'Static pages',
    ];

    /** The guest votes' switches, in the order the tab shows them, and what each does. */
    public const GUEST_VOTE_SWITCHES = [
        'enabled' => ['Guests can vote', 'A guest votes and rates without an account, and sees the results at once. Their votes wait on the server for an account, kept by their browser, and count when they sign up or sign in; an account that has not confirmed its email votes the same way until it does. Waiting votes never change a post’s counts. Off, a guest’s vote asks them to sign in, as before.'],
        'mark_waiting' => ['Mark a waiting vote with +1', 'A dashed +1 or −1 beside the post’s score while the visitor’s vote on it waits. A waiting rating answer is always marked “not counted yet”.'],
        'taste_match' => ['Show the taste match', 'Above the sign-in, how often the waiting votes agree with most voters — “Your pick was the most popular, or tied for it, on 2 of 3 votes” — from the third vote on a post someone else has voted on too; a vote nobody else has cast beside is not counted.'],
    ];

    /** When the sign-in dialog opens by itself for a guest's waiting votes. */
    public const GUEST_VOTE_WINDOWS = [
        GuestVoteSettings::OPEN_AFTER_VOTES => ['label' => 'After some votes', 'help' => 'At the numbers of waiting votes below, once each a visit; the bar opens it any time.'],
        GuestVoteSettings::OPEN_ON_TAP => ['label' => 'Only when the bar is tapped', 'help' => 'Never by itself: only from the bar that counts the waiting votes.'],
    ];

    /** The language ranking's switches, in the order the tab shows them, and what each does. */
    public const LANGUAGE_SWITCHES = [
        'enabled' => ['Rank posts by language', 'The feed shows fresh posts in the visitor’s language first, then fresh English ones, then the rest. Off, every feed keeps its usual order.'],
        'comments_first' => ['Comments in the visitor’s language first', 'Under each post, comments in the visitor’s language come before the others, in the chosen order. Only while ranking by language is on.'],
        'ai_checks' => ['Check languages with OpenAI', 'A minute after a post or a comment is written, OpenAI reads its text again to tell its language more surely, through the Translation AI account. Off, the server’s own reading stands.'],
    ];

    /** The language ranking's numbers: label, help, least, most and what they count. */
    public const LANGUAGE_NUMBERS = [
        'guest_window_days' => ['Fresh window for guests', 'A post in a guest’s language counts as fresh, and goes first, for this many days.', 1, 30, 'days'],
        'member_window_days' => ['Longest fresh window for members', 'A member’s posts count as fresh since their previous visit — at least a day, at most this many days.', 1, 30, 'days'],
        'hit_every' => ['A strong post in another language every', 'In New and Hot on the home feed, one place in this many shows a post in another language that gathered many votes. 0 shows none.', 0, 50, 'places'],
        'hit_top_percent' => ['How strong a post in another language has to be', 'Among this top percent of the week’s posts by the votes and comments gathered, with at least three net votes up.', 1, 50, '%'],
        'hot_floor_percentile' => ['Hot: lift posts in the visitor’s language only above', 'In Hot, a post in the visitor’s language goes first only when its score is above this percentile of the last two days’ posts. 0 lifts every one; small languages have few posts to spare.', 0, 90, 'percentile'],
        'ai_checks_per_day' => ['OpenAI checks per day', 'At most this many texts are sent to OpenAI a day (UTC). About $0.02 per 1,000.', 0, 100000, 'texts'],
    ];

    /** The site's identity and the names of what people post, in their tabs and order. */
    public const TEXT_FIELDS = [
        'identity' => ['site_name' => 'Shown in the header, the browser tab and emails.', 'site_tagline' => 'A short line beside the site name.', 'site_description' => 'Used for search results and link previews.'],
        'labels' => ['object_singular_name' => 'Used in buttons and messages, as in “Report this post”.', 'object_plural_name' => 'Used in counts and headings, as in “1,231 posts”.', 'upload_cta_label' => 'The label of the main upload button.', 'feed_title' => 'The heading above the main feed.'],
    ];

    /** The text fields a project cannot leave blank. */
    public const REQUIRED = ['site_name', 'object_singular_name', 'object_plural_name', 'upload_cta_label', 'feed_title'];

    /** Each feature flag and what it does. */
    public const FLAGS = [
        'show_comments' => 'Comment threads under posts. Turning this off hides existing comments without deleting them.',
        'show_share_buttons' => 'Share links on post pages.',
        'show_vote_breakdown' => 'Per-option vote counts on each post instead of a single total.',
        'show_follow_buttons' => 'Lets people follow each other and get a following feed.',
        'post_detail_overlay_mode' => 'Posts open in an overlay above the feed instead of a page of their own.',
        'show_saved_posts' => 'People can save posts to a private list.',
        'allow_user_uploads' => 'Turn off to pause all new posts across the site. Existing posts stay visible.',
        'allow_url_imports' => 'A post can start from a link: the server fetches the page and its picture. Off, pictures are uploaded only.',
        'autoplay_feed_videos' => 'A video in the feed starts by itself, muted, while most of it is on screen, one at a time, and pauses when scrolled away; its file is fetched as it comes near. Off, a video shows its poster with a play button, and starts, and is fetched, only when that is pressed.',
        'endless_feed' => 'The feed goes on by itself: the next posts load as someone nears the last one. Off, it is split into numbered pages. Search engines reach every post by the pages’ addresses either way.',
        'feed_votes_under_post' => 'A post card in a feed shows its up and down votes in its bottom row, beside comments and sharing, as a post’s own page does, and the post takes the card’s whole width. Off, the votes stand upright at the card’s left side.',
        'allow_guest_viewing' => 'Visitors can browse without an account. Off means every page asks to sign in.',
        'guest_actions_open_sign_up' => 'A guest who votes, rates or votes on a comment is offered sign-up instead of sign-in, if no account has used their browser before. Off, they are asked to sign in, as before.',
        'google_one_tap' => 'Google’s own button takes the place of Continue with Google, in the sign-in dialog, on the sign-in pages and on a game’s sign-up: it names the visitor’s Google account and signs them in in a small Google window over the page, never sending them to Google and back. A game’s Full Result may also offer Google’s sign-in card by itself. Google’s script loads only where the button is shown. Needs this site in the Google client’s Authorized JavaScript origins; the privacy page should name Google sign-in. Off, Continue with Google goes to Google and back, as before.',
        'allow_games' => 'Live games can be played at /games/… Off, every game page answers that it does not exist; games are still edited, published and previewed here.',
        'language_editions' => 'Each language the site offers besides English has an edition of its own at /de/…, /ru/… — the same pages, whose links keep the prefix. Someone who chose a language reads every edition in it; someone who never chose, a search engine among them, reads an edition in its language. Entering through one changes nothing anyone chose, and nobody is sent elsewhere by their language; the language switcher moves a reader of an edition to the same page in the chosen language’s. /en/… leads to the plain address for good. Off, every /de/… address leads to the plain one and no link carries a prefix.',
        'live_updates' => 'A signed-in member’s open page shows a new notification on the bell the moment it happens, with no reload. Needs the live-updates service on the server, which Prepare Host installs; without it a page asks every half a minute instead, which costs the server more. Off, the bell counts when a page is opened, as before.',
        'allow_engagement' => 'Members see Engagement: their level by their name, My Guru Journey, and the moment they reach a new level. Off, nobody sees any of it, while Engagement keeps recording what members do and counting their XP.',
        'keep_ip_addresses' => 'Keeps the IP address each member signed up from and the one their latest visit started from, for admins to see who shares an address. Update the privacy page first: it may say the site keeps no IP address. Off, only the country, the city and a one-way hash of the address are kept, which still finds the accounts that share one. Switching it off forgets the addresses kept so far.',
    ];

    /** The flags that lock people out when switched off, so switching them off asks first. */
    public const GUARDED_FLAGS = ['allow_user_uploads', 'allow_guest_viewing'];

    protected string $view = 'filament.pages.project-settings';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::CONFIGURATION;

    protected static ?string $navigationLabel = null;

    protected static ?string $title = null;

    protected static ?string $slug = 'project-settings';

    protected static ?int $navigationSort = 10;

    /** The hosts the site's files are served from, each tried before it is saved, and what one looks like. */
    private const array ADDRESSES = ['media_url' => 'https://media.example.com', 'static_url' => 'https://static.example.com'];

    /** The open tab, in the address so a link or a reload opens it. Typed loosely: anything else opens the first. */
    #[Url(except: 'identity')]
    public mixed $tab = 'identity';

    /** The static page the Static pages tab edits. */
    #[Url(except: 'about')]
    public mixed $page = 'about';

    /** @var array<string, mixed> the draft */
    public ?array $data = [];

    /** @var array<string, mixed> what is saved, as the draft holds it */
    #[Locked]
    public array $saved = [];

    /** The confirmation on screen: `flag:{flag}` or `provider:{provider}`. */
    #[Locked]
    public ?string $confirming = null;

    public static function getNavigationLabel(): string
    {
        return __('admin.project_settings.nav_label');
    }

    public function getTitle(): string
    {
        return 'Project settings';
    }

    public static function canAccess(): bool
    {
        return Gate::allows('manage-project-settings');
    }

    public function mount(): void
    {
        $this->tab = is_string($this->tab) && array_key_exists($this->tab, self::TABS) ? $this->tab : 'identity';
        $this->page = in_array($this->page, self::pageKeys(), true) ? $this->page : 'about';

        $this->data = $this->saved = self::draftOf(ProjectSettings::query()->find(1));
    }

    /**
     * The draft of the row as it is stored.
     *
     * @return array<string, mixed>
     */
    private static function draftOf(?ProjectSettings $settings): array
    {
        // What the project stores, as it stores it: a page with no text shows
        // empty, not filled in from config. An installation without a row
        // shows the bootstrap it would be created from. English only: the
        // translations are Translation Center's to edit, so they are never
        // in this draft, and saving it cannot write back a stale copy of them.
        $stored = $settings ? $settings->toArray() : app(ProjectSettingsManager::class)->defaults();
        $defaults = app(ProjectSettingsManager::class)->defaults();
        $data = [];

        foreach ([...array_keys(self::TEXT_FIELDS['identity']), ...array_keys(self::TEXT_FIELDS['labels'])] as $field) {
            $data[$field] = $stored[$field] ?? null;
        }

        $data['default_theme'] = $stored['default_theme'] ?? $defaults['default_theme'];
        $data['default_sort'] = $stored['default_sort'] ?? $defaults['default_sort'];

        foreach (array_keys(self::FLAGS) as $flag) {
            $data['feature_flags'][$flag] = (bool) ($stored['feature_flags'][$flag] ?? $defaults['feature_flags'][$flag] ?? false);
        }

        // Every provider is on until it is switched off; an unsaved row or
        // a provider added later must not render as switched off.
        foreach (SocialProvider::values() as $provider) {
            $data['sign_in_providers'][$provider] = (bool) ($stored['sign_in_providers'][$provider] ?? true);
        }

        // What the site is, as Content Studio's generation is told it (StudioProjectProfile); empty until written.
        $data['content_studio_profile'] = is_string($stored['content_studio_profile'] ?? null) ? $stored['content_studio_profile'] : '';

        // One domain a line, as the field shows them; saved as the list BlockedImportDomains reads.
        $data['blocked_import_domains'] = implode("\n", array_filter(is_array($stored['blocked_import_domains'] ?? null) ? $stored['blocked_import_domains'] : [], is_string(...)));

        foreach (self::ADDRESSES as $address => $example) {
            $data[$address] = is_string($stored[$address] ?? null) ? $stored[$address] : '';
        }

        $data['language_ranking'] = LanguageRankingSettings::fromArray(is_array($stored['language_ranking'] ?? null) ? $stored['language_ranking'] : [])->toArray();

        // The numbers the dialog opens at as the field shows them, "3, 10"; saved as the list GuestVoteSettings reads.
        $guestVotes = GuestVoteSettings::fromArray(is_array($stored['guest_votes'] ?? null) ? $stored['guest_votes'] : [])->toArray();
        $data['guest_votes'] = [...$guestVotes, 'open_after' => implode(', ', $guestVotes['open_after'])];

        foreach (self::pageKeys() as $key) {
            $english = is_array($stored['static_pages'][$key][TranslatableField::REFERENCE_LOCALE] ?? null) ? $stored['static_pages'][$key][TranslatableField::REFERENCE_LOCALE] : [];
            $data['static_pages'][$key][TranslatableField::REFERENCE_LOCALE] = ['content' => $english['content'] ?? null];
        }

        return $data;
    }

    /** A tab or a page that does not exist opens the first. */
    public function updatedTab(): void
    {
        $this->tab = is_string($this->tab) && array_key_exists($this->tab, self::TABS) ? $this->tab : 'identity';
    }

    public function updatedPage(): void
    {
        $this->page = in_array($this->page, self::pageKeys(), true) ? $this->page : 'about';
    }

    /**
     * Switching off what locks people out asks first: guest viewing, uploads
     * and a sign-in provider. The switch goes back on until the dialog says
     * so; nothing is saved either way until Save.
     */
    public function updatedData(mixed $value, string $key): void
    {
        [$group, $name] = array_pad(explode('.', $key, 2), 2, null);

        if ($value !== false) {
            return;
        }

        if ($group === 'feature_flags' && in_array($name, self::GUARDED_FLAGS, true)) {
            $this->data['feature_flags'][$name] = true;
            $this->confirming = "flag:{$name}";
        }

        if ($group === 'sign_in_providers' && SocialProvider::tryFrom((string) $name) !== null) {
            $this->data['sign_in_providers'][$name] = true;
            $this->confirming = "provider:{$name}";
        }
    }

    /** Switches off what the confirmation on screen is about, in the draft. */
    public function confirmSwitchOff(): void
    {
        [$kind, $name] = array_pad(explode(':', (string) $this->confirming, 2), 2, null);

        if ($kind === 'flag' && in_array($name, self::GUARDED_FLAGS, true)) {
            $this->data['feature_flags'][$name] = false;
        }

        if ($kind === 'provider' && SocialProvider::tryFrom((string) $name) !== null) {
            $this->data['sign_in_providers'][$name] = false;
        }

        $this->closeConfirmation();
    }

    public function closeConfirmation(): void
    {
        $this->confirming = null;
    }

    #[On('discard-project-settings')]
    public function discard(): void
    {
        $this->data = $this->saved;
        $this->resetErrorBag();
    }

    #[On('save-project-settings')]
    public function save(): void
    {
        $fields = ProjectTranslationCatalog::FIELDS;
        $rules = [];
        $messages = [];

        foreach ([...self::TEXT_FIELDS['identity'], ...self::TEXT_FIELDS['labels']] as $field => $help) {
            [$limit] = $fields['project_settings'][$field];
            $rules["data.{$field}"] = [in_array($field, self::REQUIRED, true) ? 'required' : 'nullable', 'string', "max:{$limit}"];
            $messages["data.{$field}.required"] = 'Enter the '.Str::lower(self::fieldLabel($field)).'.';
            $messages["data.{$field}.max"] = 'Keep it to '.number_format($limit).' characters or fewer.';
        }

        $rules['data.default_theme'] = ['required', 'in:system,light,dark'];
        $rules['data.default_sort'] = ['required', 'in:hot,new,top'];

        // Each flag and provider the project has, and nothing a request adds beside them.
        foreach (array_keys(self::FLAGS) as $flag) {
            $rules["data.feature_flags.{$flag}"] = ['required', 'boolean'];
        }

        foreach (SocialProvider::values() as $provider) {
            $rules["data.sign_in_providers.{$provider}"] = ['required', 'boolean'];
        }

        foreach (array_keys(self::LANGUAGE_SWITCHES) as $switch) {
            $rules["data.language_ranking.{$switch}"] = ['required', 'boolean'];
        }

        foreach (self::LANGUAGE_NUMBERS as $number => [$label, , $least, $most]) {
            $rules["data.language_ranking.{$number}"] = ['required', 'integer', "between:{$least},{$most}", ...($number === 'hit_every' ? ['not_in:1'] : [])];
            $messages["data.language_ranking.{$number}.not_in"] = 'Enter 0 to show none, or a number from 2 to 50: a strong post at every place would leave no feed.';
            $messages["data.language_ranking.{$number}.required"] = "Enter a whole number from {$least} to ".number_format($most).'.';
            $messages["data.language_ranking.{$number}.integer"] = "Enter a whole number from {$least} to ".number_format($most).'.';
            $messages["data.language_ranking.{$number}.between"] = "Enter a whole number from {$least} to ".number_format($most).'.';
        }

        foreach (array_keys(self::GUEST_VOTE_SWITCHES) as $switch) {
            $rules["data.guest_votes.{$switch}"] = ['required', 'boolean'];
        }

        $rules['data.guest_votes.open_window'] = ['required', 'in:'.implode(',', array_keys(self::GUEST_VOTE_WINDOWS))];
        // Only while the dialog opens after some votes: on a tap the field is hidden, and what it holds stays as stored.
        $rules['data.guest_votes.open_after'] = ['exclude_unless:data.guest_votes.open_window,'.GuestVoteSettings::OPEN_AFTER_VOTES, 'required', 'string', 'max:100', function (string $attribute, mixed $value, \Closure $fail): void {
            $parts = is_string($value) ? (preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: []) : [];
            $valid = array_filter($parts, fn (string $part): bool => preg_match('/\A[0-9]+\z/', $part) === 1 && (int) $part >= 1 && (int) $part <= GuestVoteSettings::HIGHEST_OPENING);
            $distinct = array_unique(array_map(intval(...), $valid));

            // Every part a number the dialog can open at, and no more different ones than it keeps: nothing dropped unsaid.
            if ($parts === [] || count($valid) !== count($parts) || count($distinct) > GuestVoteSettings::MOST_OPENINGS) {
                $fail('Enter up to '.GuestVoteSettings::MOST_OPENINGS.' numbers of waiting votes the dialog opens at, as 3, 10: whole numbers from 1 to '.GuestVoteSettings::HIGHEST_OPENING.'.');
            }
        }];
        $messages['data.guest_votes.open_after.required'] = 'Enter the numbers of waiting votes the dialog opens at, as 3, 10: whole numbers from 1 to '.GuestVoteSettings::HIGHEST_OPENING.'.';
        $rules['data.guest_votes.keep_days'] = ['required', 'integer', 'between:1,'.GuestVoteSettings::LONGEST_KEEP_DAYS];
        $messages['data.guest_votes.keep_days.required'] = 'Enter a whole number from 1 to '.GuestVoteSettings::LONGEST_KEEP_DAYS.'.';
        $messages['data.guest_votes.keep_days.integer'] = 'Enter a whole number from 1 to '.GuestVoteSettings::LONGEST_KEEP_DAYS.'.';
        $messages['data.guest_votes.keep_days.between'] = 'Enter a whole number from 1 to '.GuestVoteSettings::LONGEST_KEEP_DAYS.'.';

        $rules['data.blocked_import_domains'] = ['nullable', 'string', 'max:50000', function (string $attribute, mixed $value, \Closure $fail): void {
            ['domains' => $domains, 'invalid' => $invalid] = BlockedImportDomains::parse((string) $value);

            if ($invalid !== []) {
                $fail('Not a domain: '.ContentTranslationStatus::inWords(array_map(fn (string $entry): string => '“'.Str::limit($entry, 60).'”', $invalid)).'. Enter one a line, as example.com.');
            } elseif (count($domains) > BlockedImportDomains::MAX) {
                $fail('Keep it to '.BlockedImportDomains::MAX.' domains or fewer.');
            }
        }];

        $rules['data.content_studio_profile'] = ['nullable', 'string', 'max:'.StudioProjectProfile::MAX_CHARS];
        $messages['data.content_studio_profile.max'] = 'Keep it to '.number_format(StudioProjectProfile::MAX_CHARS).' characters or fewer.';

        // Pictures of a cloud store come from the address alone.
        $cloud = in_array($store = app(ProjectSettingsManager::class)->current()->mediaStore(), [null, MediaStoreProvider::Server], true) ? null : $store;
        $messages['data.media_url.required'] = "The site keeps its pictures and video at {$cloud?->label()}, and they are served from this address alone. Keep them on this server again first.";
        // An address already saved is not asked again: a service that is down now must not keep every other setting from being saved.
        foreach (self::ADDRESSES as $setting => $example) {
            $rules["data.{$setting}"] = [$setting === 'media_url' && $cloud !== null ? 'required' : 'nullable', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) use ($setting, $example, $cloud): void {
                $address = HostAddress::normalise((string) $value);

                if ($address === null) {
                    $fail("Enter https:// and a host with nothing after it, as {$example}.");
                } elseif ($address !== $this->saved[$setting] && ($problem = $setting === 'media_url' ? self::mediaAddressProblem($address, $cloud) : app(StaticAddressProbe::class)->problem($address)) !== null) {
                    $fail($problem);
                }
            }];
        }

        // A page's title is application text (ui.page_titles): the page gives its content alone.
        [$limit] = $fields['static_pages']['content'];

        foreach (self::pageKeys() as $key) {
            // English is what every other language falls back to, and
            // nothing falls back for English: it cannot be left blank.
            $rules["data.static_pages.{$key}.en.content"] = ['required', 'string', "max:{$limit}"];
            $messages["data.static_pages.{$key}.en.content.required"] = 'Enter the content of the '.__("admin.static_pages.{$key}").' page.';
            $messages["data.static_pages.{$key}.en.content.max"] = 'Keep it to '.number_format($limit).' characters or fewer.';
        }

        $validated = $this->validate($rules, $messages)['data'];

        foreach (['feature_flags', 'sign_in_providers'] as $switches) {
            $validated[$switches] = array_map(boolval(...), $validated[$switches]);
        }

        foreach ($validated['language_ranking'] as $key => $value) {
            $validated['language_ranking'][$key] = array_key_exists($key, self::LANGUAGE_SWITCHES) ? (bool) $value : (int) $value;
        }

        foreach (array_keys(self::GUEST_VOTE_SWITCHES) as $switch) {
            $validated['guest_votes'][$switch] = (bool) $validated['guest_votes'][$switch];
        }

        $validated['guest_votes']['keep_days'] = (int) $validated['guest_votes']['keep_days'];
        // Compared as the field shows them, so numbers typed the same way are no change; on a tap, as stored.
        $validated['guest_votes']['open_after'] = array_key_exists('open_after', $validated['guest_votes'])
            ? implode(', ', GuestVoteSettings::openings((string) $validated['guest_votes']['open_after']))
            : (string) ($this->saved['guest_votes']['open_after'] ?? '');

        foreach ([...array_keys(self::TEXT_FIELDS['identity']), ...array_keys(self::TEXT_FIELDS['labels'])] as $field) {
            $validated[$field] = is_string($validated[$field] ?? null) ? trim($validated[$field]) : null;
        }

        $validated['content_studio_profile'] = trim((string) ($validated['content_studio_profile'] ?? ''));

        foreach (array_keys(self::ADDRESSES) as $address) {
            $validated[$address] = (string) HostAddress::normalise((string) ($validated[$address] ?? ''));
        }

        // Kept as typed until it is compared with what was read, so a list
        // that was not touched is not written back.
        $validated['blocked_import_domains'] = implode("\n", BlockedImportDomains::parse((string) ($validated['blocked_import_domains'] ?? ''))['domains']);

        // Only what this draft changed is written. Another administrator may
        // have saved since the page was read, and a setting left as it was
        // read here — a sign-in provider, a flag, a page — keeps their value.
        $changed = self::changedFrom($this->saved, $validated);

        if (array_key_exists('blocked_import_domains', $changed)) {
            $changed['blocked_import_domains'] = BlockedImportDomains::parse($changed['blocked_import_domains'])['domains'];
        }

        if (array_key_exists('content_studio_profile', $changed)) {
            // Saved as none when left empty: the neutral line stands in for it.
            $changed['content_studio_profile'] = $changed['content_studio_profile'] !== '' ? $changed['content_studio_profile'] : null;
        }

        foreach (array_intersect_key($changed, self::ADDRESSES) as $setting => $address) {
            $changed[$setting] = $address !== '' ? $address : null;
        }

        if (array_key_exists('open_after', $changed['guest_votes'] ?? [])) {
            $changed['guest_votes']['open_after'] = GuestVoteSettings::openings($changed['guest_votes']['open_after']);
        }

        app(SaveProjectSettingsAction::class)->handle($changed);

        // The draft becomes the row as it is stored now — this save, and what
        // anyone else saved since the page was read — so the page shows what
        // is saved and keeps nothing a request added beside the settings.
        $this->data = $this->saved = self::draftOf(ProjectSettings::query()->find(1));
        $this->dispatch('rg-admin-toast', message: 'Project settings saved. Visitors see the changes on their next page load.', tone: 'success');
    }

    /**
     * The settings that differ from what the page was read with, nested the
     * way the action takes them: the flags, providers and page fields that
     * changed, never the ones that did not.
     *
     * @param  array<string, mixed>  $saved
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private static function changedFrom(array $saved, array $draft): array
    {
        $changed = [];

        foreach ($draft as $key => $value) {
            if (! is_array($value)) {
                if (($saved[$key] ?? null) !== $value) {
                    $changed[$key] = $value;
                }

                continue;
            }

            $nested = self::changedFrom(is_array($saved[$key] ?? null) ? $saved[$key] : [], $value);

            if ($nested !== []) {
                $changed[$key] = $nested;
            }
        }

        return $changed;
    }

    /** What keeps the address from being the one the site's pictures come from: at a cloud store, from no other place. */
    private static function mediaAddressProblem(string $address, ?MediaStoreProvider $cloud): ?string
    {
        return app(MediaAddressProbe::class)->problem($address)
            ?? app(MediaCdn::class)->problem($address)
            ?? ($cloud === null ? null : app(MediaAddressLeads::class)->problem($cloud, $address));
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $settings = ProjectSettings::query()->find(1);
        $status = app(ContentTranslationStatus::class);
        // Read once for the settings and the static pages: which of their translations need an update. A text with no
        // English shows no translation, so it has none to update.
        $outdated = $status->languages() === [] ? [] : $status->outdatedUnits(array_values(array_filter([
            ...app(ProjectTranslationCatalog::class)->unitsIn(ProjectContentSection::ProjectSettings),
            ...app(ProjectTranslationCatalog::class)->unitsIn(ProjectContentSection::StaticPages),
        ], fn (ProjectTranslationUnit $unit): bool => $unit->requiresTranslation())));

        return [
            'tab' => is_string($this->tab) && array_key_exists($this->tab, self::TABS) ? $this->tab : 'identity',
            'page' => in_array($this->page, self::pageKeys(), true) ? $this->page : 'about',
            'pages' => $this->staticPages($settings, $status, $outdated),
            'preset' => $this->preset($settings),
            'host' => (string) parse_url((string) config('app.url'), PHP_URL_HOST),
            'translations' => [
                'identity' => $this->settingsTranslations($settings, $status, array_keys(self::TEXT_FIELDS['identity']), $outdated),
                'labels' => $this->settingsTranslations($settings, $status, array_keys(self::TEXT_FIELDS['labels']), $outdated),
            ],
            'providers' => $this->providers(),
            'published' => Post::query()->published()->count(),
            'confirmation' => $this->confirmation(),
            // Read only on its own tab: it counts every published post.
            'languageStatus' => ($this->tab === 'languages') ? $this->languageStatus() : null,
        ];
    }

    /**
     * How the languages of posts and comments look now, for the Language ranking tab.
     *
     * @return array{posts: array<string, int>, checks: array<string, int>, readings: array{agreed: int, compared: int}, authors: array{agreed: int, compared: int}}
     */
    private function languageStatus(): array
    {
        $status = app(LanguageStatusQuery::class);

        return [
            'posts' => $status->postsByLanguage(),
            'checks' => $status->checks(),
            'readings' => $status->readingsAgreed(),
            'authors' => $status->textsInTheirAuthorsLanguage(),
        ];
    }

    /** The English name of a text field. */
    public static function fieldLabel(string $field): string
    {
        return match ($field) {
            'site_name' => 'Site name',
            'site_tagline' => 'Tagline',
            'site_description' => 'Description',
            'object_singular_name' => 'Singular name',
            'object_plural_name' => 'Plural name',
            'upload_cta_label' => 'Upload button label',
            'feed_title' => 'Feed title',
            default => Str::headline($field),
        };
    }

    /** @return list<string> the built-in static pages, in config order */
    private static function pageKeys(): array
    {
        return array_map(strval(...), array_keys((array) config('static-pages.defaults', [])));
    }

    /**
     * The installation preset, and the values it gives the settings it
     * controls — the names of what people post, the defaults and the feature
     * flags — by their path in the draft, for the browser to compare.
     *
     * @return array{applied: bool, label: ?string, status: string, values: array<string, string|bool>, labels: array<string, string>}
     */
    private function preset(?ProjectSettings $settings): array
    {
        $key = $settings?->preset_applied_at !== null ? $settings->active_preset_key : null;
        $preset = $key !== null ? config("project_presets.{$key}") : null;
        $values = [];
        $labels = [];

        if (is_array($preset)) {
            foreach (array_keys(self::TEXT_FIELDS['labels']) as $field) {
                $value = $preset['settings'][$field][TranslatableField::REFERENCE_LOCALE] ?? null;

                if (is_string($value)) {
                    $values[$field] = $value;
                    $labels[$field] = self::fieldLabel($field);
                }
            }

            foreach (['default_theme' => 'Default theme', 'default_sort' => 'Default sort'] as $field => $label) {
                if (is_string($preset['settings'][$field] ?? null)) {
                    $values[$field] = $preset['settings'][$field];
                    $labels[$field] = $label;
                }
            }

            foreach (array_keys(self::FLAGS) as $flag) {
                if (is_bool($preset['feature_flags'][$flag] ?? null)) {
                    $values["feature_flags.{$flag}"] = $preset['feature_flags'][$flag];
                    $labels["feature_flags.{$flag}"] = __("admin.fields.{$flag}");
                }
            }
        }

        return [
            'applied' => is_array($preset),
            'label' => is_array($preset) ? (string) ($preset['label'] ?? $key) : null,
            'status' => app(ProjectPresetStatusService::class)->display(),
            'values' => $values,
            'labels' => $labels,
        ];
    }

    /**
     * Which offered languages miss which of these settings, in words, and
     * Translation Center on the first missing one.
     *
     * @param  list<string>  $fields
     * @param  array<string, list<string>>  $outdated  the units to update in each language (ContentTranslationStatus::outdatedUnits())
     * @return array{text: string, url: ?string, update: ?string}
     */
    private function settingsTranslations(?ProjectSettings $settings, ContentTranslationStatus $status, array $fields, array $outdated): array
    {
        $units = [];

        foreach ($fields as $field) {
            if (filled($settings?->{$field})) {
                $units["project_settings:{$field}"] = $status->chips($settings->{"{$field}_translations"});
            }
        }

        $outdated = ContentTranslationStatus::outdatedAmong($outdated, array_keys($units));

        return [
            'text' => $status->summary($units, fn (string $unit): string => Str::lower(self::fieldLabel(Str::after($unit, ':'))), $outdated),
            'url' => $units === [] || $status->languages() === [] ? null : $status->translateUnitsUrl(ProjectContentSection::ProjectSettings, $units),
            'update' => $status->canTranslate() ? $status->updateUrl(ProjectContentSection::ProjectSettings, $outdated) : null,
        ];
    }

    /**
     * Each static page: its name, how many offered languages miss its
     * content, and Translation Center on the first missing one. Its title is
     * application text (ui.page_titles), never the project's to translate.
     *
     * @param  array<string, list<string>>  $outdated  the units to update in each language (ContentTranslationStatus::outdatedUnits())
     * @return array<string, array{label: string, url: string, missing: int, outdated: int, translations: string, translate: ?string, update: ?string}>
     */
    private function staticPages(?ProjectSettings $settings, ContentTranslationStatus $status, array $outdated): array
    {
        $stored = is_array($settings?->static_pages) ? $settings->static_pages : [];
        $pages = [];

        foreach (self::pageKeys() as $key) {
            $units = [];

            foreach (array_keys(ProjectTranslationCatalog::FIELDS['static_pages']) as $field) {
                $translations = [];

                foreach (array_keys($status->languages()) as $locale) {
                    $translations[$locale] = $stored[$key][$locale][$field] ?? null;
                }

                $units["static_pages:{$key}:{$field}"] = $status->chips($translations);
            }

            $missing = count(array_filter(array_keys($status->languages()), fn (string $locale): bool => collect($units)->contains(fn (array $chips): bool => collect($chips)->firstWhere('code', $locale)['value'] === null)));
            $pageOutdated = ContentTranslationStatus::outdatedAmong($outdated, array_keys($units));

            $pages[$key] = [
                'label' => __("admin.static_pages.{$key}"),
                'url' => route("pages.{$key}"),
                'missing' => $missing,
                // The languages with a translation of the page to update, shown in the list when none is missing.
                'outdated' => count($pageOutdated),
                'translations' => $status->summary($units, fn (string $unit): string => Str::afterLast($unit, ':'), $pageOutdated),
                'translate' => $status->languages() === [] ? null : $status->translateUnitsUrl(ProjectContentSection::StaticPages, $units),
                'update' => $status->canTranslate() ? $status->updateUrl(ProjectContentSection::StaticPages, $pageOutdated) : null,
            ];
        }

        return $pages;
    }

    /**
     * Each sign-in provider: whether its keys are set on the server, and how
     * many accounts sign in with it.
     *
     * @return list<array{value: string, label: string, configured: bool, keys: string, accounts: int}>
     */
    private function providers(): array
    {
        $availability = app(SocialProviderAvailability::class);
        $accounts = app(SocialProvidersInUseQuery::class)->counts();

        return array_map(function (SocialProvider $provider) use ($availability, $accounts): array {
            $prefix = strtoupper($provider->value);

            return [
                'value' => $provider->value,
                'label' => $provider->label(),
                'configured' => $availability->isConfigured($provider),
                'keys' => "{$prefix}_CLIENT_ID, {$prefix}_CLIENT_SECRET",
                'accounts' => (int) ($accounts[$provider->value] ?? 0),
            ];
        }, SocialProvider::cases());
    }

    /**
     * The switch-off confirmation on screen, while it still applies.
     *
     * @return array{kind: string, name: string, label: string, accounts: int}|null
     */
    private function confirmation(): ?array
    {
        [$kind, $name] = array_pad(explode(':', (string) $this->confirming, 2), 2, null);

        return match (true) {
            $kind === 'flag' && in_array($name, self::GUARDED_FLAGS, true) => ['kind' => 'flag', 'name' => $name, 'label' => __("admin.fields.{$name}"), 'accounts' => 0],
            $kind === 'provider' && ($provider = SocialProvider::tryFrom((string) $name)) !== null => ['kind' => 'provider', 'name' => $provider->value, 'label' => $provider->label(), 'accounts' => (int) (app(SocialProvidersInUseQuery::class)->counts()[$provider->value] ?? 0)],
            default => null,
        };
    }
}
