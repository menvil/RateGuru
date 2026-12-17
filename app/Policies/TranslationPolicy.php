<?php

namespace App\Policies;

use App\Models\User;

/**
 * Who translates: Translation Center and what it does — the project's
 * content saved in any language, AI suggestions and background generation,
 * the site's own texts shown. An administrator, and a translator, whose role
 * is exactly this; never a moderator, who moderates and nothing else.
 *
 * Role AND lifecycle, as the rest of the panel: a sanctioned administrator or
 * translator keeps the role and loses the capability until restored.
 */
final class TranslationPolicy
{
    public function translate(User $user): bool
    {
        return ($user->isAdmin() || $user->isTranslator()) && $user->canAccessPrivilegedPanel();
    }

    /** Whether the Translation notices bell is always in their top bar: a translator's work is suggesting. */
    public function keepNotices(User $user): bool
    {
        return $user->isTranslator() && $user->canAccessPrivilegedPanel();
    }
}
