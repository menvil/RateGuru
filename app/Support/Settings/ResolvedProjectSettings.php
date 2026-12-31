<?php

namespace App\Support\Settings;

use App\Enums\MediaStoreProvider;
use App\Enums\SocialProvider;
use App\Support\Languages\LanguageRankingSettings;
use App\Support\Translations\TranslatableField;
use App\Support\Votes\GuestVoteSettings;

class ResolvedProjectSettings
{
    /** @param  array<string, mixed>  $data  the settings row over the defaults (ProjectSettingsManager::current()) */
    public function __construct(private readonly array $data) {}

    public function siteName(): string
    {
        return TranslatableField::resolve(
            $this->data['site_name_translations'] ?? null,
            $this->data['site_name']
        );
    }

    public function siteTagline(): ?string
    {
        $value = TranslatableField::resolve(
            $this->data['site_tagline_translations'] ?? null,
            $this->data['site_tagline'] ?? ''
        );

        return $value !== '' ? $value : null;
    }

    public function siteDescription(): ?string
    {
        $value = TranslatableField::resolve(
            $this->data['site_description_translations'] ?? null,
            $this->data['site_description'] ?? ''
        );

        return $value !== '' ? $value : null;
    }

    public function objectSingularName(): string
    {
        return TranslatableField::resolve(
            $this->data['object_singular_name_translations'] ?? null,
            $this->data['object_singular_name']
        );
    }

    public function objectPluralName(): string
    {
        return TranslatableField::resolve(
            $this->data['object_plural_name_translations'] ?? null,
            $this->data['object_plural_name']
        );
    }

    public function uploadCtaLabel(): string
    {
        return TranslatableField::resolve(
            $this->data['upload_cta_label_translations'] ?? null,
            $this->data['upload_cta_label']
        );
    }

    public function feedTitle(): string
    {
        return TranslatableField::resolve(
            $this->data['feed_title_translations'] ?? null,
            $this->data['feed_title']
        );
    }

    /**
     * A static page in the current language.
     *
     * Its title is application text: the standard name of the page
     * (`ui.page_titles`), translated in the repository like the links that
     * lead to it. A title the project stored before titles were application
     * text stays in the row and is never read.
     *
     * Its content is the project's: the stored text of that language,
     * otherwise the stored English. Only what the project stores is shown —
     * config/static-pages.php seeded it once and is not read here. It may be
     * missing until it is filled in, which shows as empty.
     *
     * The page itself must be one the application has (config keys name the
     * built-in pages).
     *
     * @return array{title: string, content: string}
     */
    public function staticPage(string $pageKey): array
    {
        if (! array_key_exists($pageKey, (array) config('static-pages.defaults', []))) {
            throw new \InvalidArgumentException("Unknown static page [{$pageKey}].");
        }

        $page = $this->data['static_pages'][$pageKey] ?? [];
        $page = is_array($page) ? $page : [];

        return [
            'title' => __("ui.page_titles.{$pageKey}"),
            'content' => $this->staticPageText($page, app()->getLocale(), 'content'),
        ];
    }

    /**
     * The codes stored as offered, unvalidated: null when the project never
     * chose (the languages enabled by default are offered), and an empty list
     * for a value that is not a list at all. LocaleManager::enabled() decides
     * what they mean.
     *
     * @return array<mixed>|null
     */
    public function enabledLocales(): ?array
    {
        $stored = $this->data['enabled_locales'] ?? null;

        if ($stored === null) {
            return null;
        }

        return is_array($stored) ? $stored : [];
    }

    public function defaultTheme(): string
    {
        return $this->data['default_theme'];
    }

    public function defaultSort(): string
    {
        return $this->data['default_sort'];
    }

    public function activePresetKey(): ?string
    {
        return $this->data['active_preset_key'];
    }

    public function featureFlag(string $key, bool $default = true): bool
    {
        return (bool) ($this->data['feature_flags'][$key] ?? $default);
    }

    /**
     * How the feed and the threads put the viewer's language first.
     */
    public function languageRanking(): LanguageRankingSettings
    {
        return LanguageRankingSettings::fromArray(is_array($this->data['language_ranking'] ?? null) ? $this->data['language_ranking'] : []);
    }

    /**
     * Whether guests vote, and how their waiting votes are shown.
     */
    public function guestVotes(): GuestVoteSettings
    {
        return GuestVoteSettings::fromArray(is_array($this->data['guest_votes'] ?? null) ? $this->data['guest_votes'] : []);
    }

    /**
     * The sites a link may not be imported from, as BlockedImportDomains keeps them.
     *
     * @return list<string>
     */
    public function blockedImportDomains(): array
    {
        $domains = $this->data['blocked_import_domains'] ?? [];

        return is_array($domains) ? array_values(array_filter($domains, is_string(...))) : [];
    }

    /**
     * The site in English as it is told to Content Studio's generation —
     * its name, untranslated — and what an administrator wrote of it for
     * the generation (StudioProjectProfile); none until written.
     */
    public function englishSiteName(): string
    {
        return (string) $this->data['site_name'];
    }

    public function contentStudioProfile(): ?string
    {
        $profile = $this->data['content_studio_profile'] ?? null;

        return is_string($profile) && trim($profile) !== '' ? trim($profile) : null;
    }

    /**
     * The address pictures and video are served from, as
     * `https://media.example.com`; null for the disk's own.
     */
    public function mediaUrl(): ?string
    {
        return $this->address('media_url');
    }

    /** The address the pages' scripts, styles and fonts are served from, as `https://static.example.com`; null for the site's own. */
    public function staticUrl(): ?string
    {
        return $this->address('static_url');
    }

    private function address(string $setting): ?string
    {
        $url = $this->data[$setting] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    /** Where the site keeps its pictures and video; null while it has never chosen (App\Services\Media\MediaDisks). */
    public function mediaStore(): ?MediaStoreProvider
    {
        return MediaStoreProvider::tryFrom((string) ($this->data['media_store'] ?? ''));
    }

    /**
     * Whether the admin has left sign-in with this provider on. Every
     * provider is on until it is explicitly switched off. Whether it can
     * actually be used also depends on its keys — see
     * SocialProviderAvailability.
     */
    public function signInProviderTurnedOn(SocialProvider $provider): bool
    {
        $providers = $this->data['sign_in_providers'] ?? [];

        return (bool) (is_array($providers) ? ($providers[$provider->value] ?? true) : true);
    }

    /** @param  array<string, mixed>  $page  the page as the project stores it */
    private function staticPageText(array $page, string $locale, string $field): string
    {
        $english = $this->staticPageField($page, TranslatableField::REFERENCE_LOCALE, $field);

        // A field with no English is empty in every language, a translation left behind included.
        return $english === null ? '' : ($this->staticPageField($page, $locale, $field) ?? $english);
    }

    /**
     * One field of one language of a page, or null where it has no text
     * (TranslatableField::isPresent()).
     *
     * @param  array<string, mixed>  $page
     */
    private function staticPageField(array $page, string $locale, string $field): ?string
    {
        $value = is_array($page[$locale] ?? null) ? ($page[$locale][$field] ?? null) : null;

        return TranslatableField::isPresent($value) ? $value : null;
    }
}
