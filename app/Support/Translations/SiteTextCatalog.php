<?php

namespace App\Support\Translations;

use Illuminate\Support\Str;

/**
 * The application's own text — menus, buttons, emails, errors — as Translation
 * Center lists it: every line of the catalogs each language translates
 * (lang/{locale}/*.php, read through TranslationCatalogInspector), English
 * beside a language's text, catalog by catalog in their files' order.
 *
 * These lines are read from the release's files at runtime and nowhere else,
 * and change only with a release (lang/README.md); nothing here writes them.
 * The catalogs only ever read in English (the admin panel) are not listed,
 * as no language translates them.
 */
final class SiteTextCatalog
{
    /**
     * What each catalog holds, as the page names it: its area, and a sentence
     * on where its lines are read. Catalogs Laravel reads itself say so, since
     * the code names none of their lines.
     */
    public const array AREAS = [
        'ui' => ['Interface', 'Menus, feeds, posts, comments and the messages across the site.'],
        'auth' => ['Sign-in and sign-up', 'Signing in and up, confirming an account and keeping it safe.'],
        'mail' => ['Emails', 'The emails the site sends: subjects, greetings, text and buttons.'],
        'validation' => ['Form errors', 'The errors under a form’s fields. Laravel’s validator writes them, with the field’s name in :attribute.'],
        'passwords' => ['Password reset', 'The messages of resetting a password. Laravel’s password broker writes them.'],
        'profile' => ['Profiles', 'A member’s profile page and the settings of their account.'],
        'engagement' => ['Levels and medals', 'Levels, medals and the moments a member is told about them.'],
        'games' => ['Games', 'Playing a game, duels and their results.'],
        'follows' => ['Following', 'Following authors, and the notices it brings.'],
        'saved_posts' => ['Saved posts', 'Saving posts and the list of saved ones.'],
        'sharing' => ['Sharing', 'Sharing a post: the share menu and its networks.'],
        'push' => ['Push notifications', 'Asking for push notifications, their settings and their kinds.'],
        'import' => ['Importing', 'Bringing a post in from a link.'],
        'seo' => ['Search results', 'What browser tabs and search results call a page and say of it, beside the site’s own name and description.'],
    ];

    /** Catalogs whose lines Laravel reads itself, by rule or by broker, so the code names none of them. */
    public const array READ_BY_LARAVEL = ['validation', 'passwords'];

    /** @var array<string, list<SiteText>> */
    private array $texts = [];

    public function __construct(private readonly TranslationCatalogInspector $catalogs = new TranslationCatalogInspector) {}

    /** @return list<string> the catalogs every language translates */
    public function catalogs(): array
    {
        return $this->catalogs->referenceCatalogs();
    }

    /**
     * Every line, in the language given: English's text for English.
     *
     * @return list<SiteText>
     */
    public function texts(string $locale): array
    {
        if (! isset($this->texts[$locale])) {
            $texts = [];

            foreach ($this->catalogs() as $catalog) {
                $translated = $this->catalogs->lines($locale, $catalog);

                foreach ($this->catalogs->lines(TranslationCatalogInspector::REFERENCE_LOCALE, $catalog) as $key => $english) {
                    if (is_string($english)) {
                        $texts[] = new SiteText("{$catalog}.{$key}", $catalog, $english, self::text($translated[$key] ?? null));
                    }
                }
            }

            $this->texts[$locale] = $texts;
        }

        return $this->texts[$locale];
    }

    /** How many lines each language translates. */
    public function count(): int
    {
        return count($this->texts(TranslationCatalogInspector::REFERENCE_LOCALE));
    }

    /**
     * One line by its key, in the language given — reading that catalog alone —
     * or null when the key names no line every language translates. Whatever
     * a browser sends is read here, so anything but such a key is null.
     */
    public function find(mixed $key, string $locale): ?SiteText
    {
        if (! is_string($key) || ! str_contains($key, '.')) {
            return null;
        }

        [$catalog, $line] = explode('.', $key, 2);

        if (! in_array($catalog, $this->catalogs(), true)) {
            return null;
        }

        $english = $this->catalogs->lines(TranslationCatalogInspector::REFERENCE_LOCALE, $catalog)[$line] ?? null;

        return is_string($english)
            ? new SiteText($key, $catalog, $english, self::text($this->catalogs->lines($locale, $catalog)[$line] ?? null))
            : null;
    }

    /** What the page calls a catalog's area; a catalog a release adds before it is named here reads as its file name. */
    public static function areaLabel(string $catalog): string
    {
        return self::AREAS[$catalog][0] ?? Str::headline($catalog);
    }

    /** Where a catalog's lines are read, or null for a catalog not described here yet. */
    public static function areaDescription(string $catalog): ?string
    {
        return self::AREAS[$catalog][1] ?? null;
    }

    private static function text(mixed $line): ?string
    {
        return is_string($line) ? $line : null;
    }
}
