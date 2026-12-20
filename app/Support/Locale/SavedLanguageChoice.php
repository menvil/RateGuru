<?php

namespace App\Support\Locale;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The language a visitor chose and the site keeps for them: the account's,
 * then the session's — a choice made earlier in this visit — then the
 * `locale` cookie's, a choice made on an earlier visit; the first of them the
 * project offers (SetLocale). Null for a visitor who never chose one — a
 * newcomer, a crawler — and for one whose every choice is no longer offered.
 */
final class SavedLanguageChoice
{
    public static function of(Request $request): ?string
    {
        $user = $request->user();
        $locales = app(LocaleManager::class);

        $chosen = [
            $user instanceof User ? $user->locale : null,
            $request->hasSession() ? $request->session()->get('locale') : null,
            $request->cookie('locale'),
        ];

        foreach ($chosen as $locale) {
            if (is_string($locale) && $locales->isEnabled($locale)) {
                return $locale;
            }
        }

        return null;
    }
}
