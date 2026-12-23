<?php

namespace App\Actions\Settings;

use App\Actions\Users\ForgetKeptIpAddressesAction;
use App\Enums\MediaStoreProvider;
use App\Models\ProjectSettings;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Translations\TranslatableField;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SaveProjectSettingsAction
{
    public function __construct(
        private readonly ProjectSettingsManager $manager,
        private readonly ForgetKeptIpAddressesAction $forgetIpAddresses,
    ) {}

    /**
     * The general settings, in English. A static page is given by its English
     * content alone (`static_pages[page][en][content]`), which replaces the
     * English of that page and leaves every other language as stored. A page
     * has no title to give: its title is application text (`ui.page_titles`).
     *
     * @param  array<string, mixed>  $settings
     */
    public function handle(array $settings): ProjectSettings
    {
        // Which languages the project offers is not a general setting: it is
        // written only by UpdateProjectLocaleSettingsAction, which keeps the
        // default among them and refuses a language with broken catalogs.
        if (array_key_exists('enabled_locales', $settings)) {
            throw new InvalidArgumentException('The offered languages are written by UpdateProjectLocaleSettingsAction, not with the other project settings.');
        }

        // Translations are Translation Center's, written one at a time by
        // UpdateProjectTranslationAction under its own checks. A copy taken
        // with these settings could only overwrite one saved since.
        foreach (array_keys($settings) as $key) {
            if (str_ends_with((string) $key, '_translations')) {
                throw new InvalidArgumentException('Translations are written by UpdateProjectTranslationAction, not with the other project settings.');
            }
        }

        $pages = $this->englishPages($settings);

        $model = DB::transaction(function () use ($settings, $pages): ProjectSettings {
            // An installation without a row starts from the same bootstrap
            // every other writer uses, not from whatever this payload holds —
            // which is why the row is the manager's to produce, not this
            // action's.
            $row = $this->manager->lockedRow();
            $keptIpAddresses = ForgetKeptIpAddressesAction::kept($row);

            if ($pages !== null) {
                // The other languages as stored now, under this row's lock — never as the caller last saw them.
                $settings['static_pages'] = $this->withEnglish($row->static_pages, $pages);
            }

            if (is_array($settings['feature_flags'] ?? null)) {
                // A flag the settings do not name keeps what is stored: the
                // page sets the flags it changed, never the others — such as
                // Content Studio's executor switch, which it does not show.
                $settings['feature_flags'] = array_merge(is_array($row->feature_flags) ? $row->feature_flags : [], $settings['feature_flags']);
            }

            if (is_array($settings['sign_in_providers'] ?? null)) {
                // Likewise a provider: one switched by someone else since the
                // page was read is never switched back by a save that did not
                // touch it.
                $settings['sign_in_providers'] = array_merge(is_array($row->sign_in_providers) ? $row->sign_in_providers : [], $settings['sign_in_providers']);
            }

            if (is_array($settings['language_ranking'] ?? null)) {
                // And a language ranking setting: the page sends the ones it changed, the others keep what is stored.
                $settings['language_ranking'] = array_merge(is_array($row->language_ranking) ? $row->language_ranking : [], $settings['language_ranking']);
            }

            if (is_array($settings['guest_votes'] ?? null)) {
                // And a guest votes setting, the same way.
                $settings['guest_votes'] = array_merge(is_array($row->guest_votes) ? $row->guest_votes : [], $settings['guest_votes']);
            }

            if (array_key_exists('media_url', $settings) && $settings['media_url'] === null && ! in_array($row->media_store, [null, MediaStoreProvider::Server->value], true)) {
                // The page read the settings before the site moved to a cloud store, whose pictures have no other address.
                throw new InvalidArgumentException('The media address cannot be taken out while the site keeps its media at a cloud store.');
            }

            $row->fill($settings)->save();
            $this->forgetIpAddresses->ifSwitchedOff($keptIpAddresses, $row);

            return $row;
        });

        $this->manager->flush();

        return $model;
    }

    /**
     * The English text of each static page the settings give, or null when
     * they give no static pages; any other language is refused.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, array<string, mixed>>|null
     */
    private function englishPages(array $settings): ?array
    {
        if (! array_key_exists('static_pages', $settings)) {
            return null;
        }

        $pages = is_array($settings['static_pages']) ? $settings['static_pages'] : [];
        $english = [];

        foreach ($pages as $page => $languages) {
            $languages = is_array($languages) ? $languages : [];

            if (array_diff(array_keys($languages), [TranslatableField::REFERENCE_LOCALE]) !== []) {
                throw new InvalidArgumentException('Static pages are given here in English only: their translations are written by UpdateProjectTranslationAction.');
            }

            $english[(string) $page] = is_array($languages[TranslatableField::REFERENCE_LOCALE] ?? null) ? $languages[TranslatableField::REFERENCE_LOCALE] : [];
        }

        return $english;
    }

    /**
     * The stored pages with the given English fields written over them: a
     * field the settings do not give keeps what is stored.
     *
     * @param  array<string, array<string, mixed>>  $english
     * @return array<string, mixed>
     */
    private function withEnglish(mixed $stored, array $english): array
    {
        $pages = is_array($stored) ? $stored : [];

        foreach ($english as $page => $texts) {
            $languages = is_array($pages[$page] ?? null) ? $pages[$page] : [];
            $current = is_array($languages[TranslatableField::REFERENCE_LOCALE] ?? null) ? $languages[TranslatableField::REFERENCE_LOCALE] : [];
            $languages[TranslatableField::REFERENCE_LOCALE] = array_merge($current, $texts);
            $pages[$page] = $languages;
        }

        return $pages;
    }
}
