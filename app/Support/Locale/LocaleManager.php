<?php

namespace App\Support\Locale;

use App\Support\Settings\ProjectSettingsManager;
use Symfony\Component\HttpFoundation\AcceptHeader;

/**
 * Which languages exist, which ones this project offers, and which one a
 * visitor gets.
 *
 * Kept apart on purpose:
 *
 *  - supported: installed with the application — declared in
 *    config/locales.php with a complete catalog. Admin translation editors and
 *    catalog checks work on these, so a language can be prepared before it is
 *    offered.
 *  - default: English, by system policy (config/locales.php `default`) — what
 *    a visitor gets when nothing else applies. Always offered; no project
 *    setting changes it.
 *  - enabled: the installed languages this project offers its visitors — the
 *    default, plus project_settings.enabled_locales once the project has
 *    chosen them, and until then the installed languages declared
 *    `enabled_by_default`. Everything a visitor can pick or be served comes
 *    from here.
 *  - fallback: the technical catalog fallback from config, for a missing
 *    catalog line. English too, but never consulted to choose a visitor's
 *    language.
 */
class LocaleManager
{
    public function __construct(private readonly ProjectSettingsManager $settings) {}

    /**
     * Every installed language, in config order.
     *
     * @return array<string, array{label: string, native: string, flag: string, enabled_by_default: bool, direction?: 'ltr'|'rtl'}>
     */
    public function supported(): array
    {
        return config('locales.supported', []);
    }

    public function isSupported(string $locale): bool
    {
        return array_key_exists($locale, $this->supported());
    }

    /**
     * The language a visitor gets when nothing about them points anywhere
     * else, and the one language that is always offered.
     */
    public function default(): string
    {
        return config('locales.default', 'en');
    }

    public function isDefault(string $locale): bool
    {
        return $locale === $this->default();
    }

    /** The technical fallback: always an installed language. */
    public function fallback(): string
    {
        $fallback = config('locales.fallback', 'en');

        return $this->isSupported($fallback) ? $fallback : (array_key_first($this->supported()) ?? 'en');
    }

    /**
     * The installed languages a project offers before it has chosen its own,
     * in config order. Bootstrap policy only: a project that has chosen
     * (enabled_locales is set) never consults it again. The default is offered
     * either way.
     *
     * @return list<string>
     */
    public function enabledByDefault(): array
    {
        return array_keys(array_filter(
            $this->supported(),
            fn (array $info): bool => $info['enabled_by_default'] === true,
        ));
    }

    /**
     * The installed languages this project offers, in config order — the
     * default always among them.
     *
     * Read defensively: a stored code that is not installed is ignored, and a
     * stored list without the default still offers it. Writes never produce
     * either (UpdateProjectLocaleSettingsAction); this only keeps an old or
     * damaged row from taking the default away.
     *
     * @return array<string, array{label: string, native: string, flag: string, enabled_by_default: bool, direction?: 'ltr'|'rtl'}>
     */
    public function enabled(): array
    {
        return $this->offeredBy($this->settings->current()->enabledLocales());
    }

    /**
     * What a stored list of languages offers, read as enabled() reads the
     * project's: also for a row locked for writing, so a change is made to
     * what it offers then.
     *
     * @param  array<mixed>|null  $stored
     * @return array<string, array{label: string, native: string, flag: string, enabled_by_default: bool, direction?: 'ltr'|'rtl'}>
     */
    public function offeredBy(?array $stored): array
    {
        // Never chosen: whatever the installed languages offer by default — so
        // a language a release adds as not enabled by default stays withheld.
        $codes = $stored === null ? $this->enabledByDefault() : array_filter($stored, is_string(...));
        $codes[] = $this->default();

        return array_intersect_key($this->supported(), array_flip($codes));
    }

    /** @return list<string> */
    public function enabledCodes(): array
    {
        return array_keys($this->enabled());
    }

    public function isEnabled(string $locale): bool
    {
        return array_key_exists($locale, $this->enabled());
    }

    /** Whether a visitor has a language to choose: with one on offer, nothing asks them to. */
    public function offersChoice(): bool
    {
        return count($this->enabled()) > 1;
    }

    /**
     * A locale to serve for a value read from somewhere: the value itself when
     * it is offered, otherwise the default. For reading only — a write of a
     * locale nobody offers is an error, not something to correct quietly.
     */
    public function enabledOrDefault(?string $locale): string
    {
        return $locale !== null && $this->isEnabled($locale) ? $locale : $this->default();
    }

    /**
     * The offered language a browser asks for, or null when it asks for none of
     * them.
     *
     * Languages are tried in the header's quality order, and each one first as
     * written and then by its primary language, so `ru-RU` reaches `ru` — unless
     * it names a script or variant other than the one installed
     * (LanguageRules::browserCandidates()): `zh-TW` does not reach the
     * installed Simplified Chinese, and the browser's next language is tried.
     * A language refused with `q=0` and the `*` wildcard never match. Null is
     * a real answer: the caller falls through to the default, never to
     * whichever offered language happens to come first.
     *
     * With $amongInstalled, any installed language matches, offered or not:
     * for a page drawn while what the project offers cannot be read.
     */
    public function fromAcceptLanguage(?string $header, bool $amongInstalled = false): ?string
    {
        foreach (AcceptHeader::fromString($header)->all() as $item) {
            if ($item->getQuality() <= 0) {
                continue;
            }

            foreach (LanguageRules::browserCandidates($item->getValue()) as $candidate) {
                if ($amongInstalled ? $this->isSupported($candidate) : $this->isEnabled($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    public function label(string $locale): string
    {
        return $this->supported()[$locale]['label'] ?? $locale;
    }

    public function nativeLabel(string $locale): string
    {
        return $this->supported()[$locale]['native'] ?? $locale;
    }

    public function flag(string $locale): string
    {
        return $this->supported()[$locale]['flag'] ?? '';
    }

    /**
     * Which way a language is read: right to left for one config/locales.php
     * declares `'direction' => 'rtl'`, left to right for every other — one
     * without the key, and one that is not installed. The language being
     * served when none is named.
     *
     * Read from the registry alone, so installing a right-to-left language is
     * a line in config/locales.php and nothing else.
     *
     * @return 'ltr'|'rtl'
     */
    public function direction(?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return ($this->supported()[$locale]['direction'] ?? 'ltr') === 'rtl' ? 'rtl' : 'ltr';
    }
}
