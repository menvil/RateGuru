<?php

namespace App\Livewire\Hooks;

use App\Support\Locale\LanguagePrefix;
use Livewire\ComponentHook;
use Livewire\Mechanisms\HandleComponents\ComponentContext;

/**
 * A component drawn at a language edition's address keeps the edition in its
 * snapshot, and an update puts it back: Livewire's update endpoint has no
 * prefix of its own, so the links an update draws — a page of the feed, a
 * profile from a comment, a redirect after an action — would otherwise leave
 * the edition. The snapshot is signed, so the value is the page's own and
 * cannot be swapped for another language's; one that has no edition any more
 * (LanguagePrefix::use()) is served plain. The interface language comes back
 * through Livewire's own SupportLocales.
 */
final class SupportLanguagePrefix extends ComponentHook
{
    /** @param  array<string, mixed>  $memo */
    public function hydrate($memo): void
    {
        $edition = $memo[LanguagePrefix::MEMO] ?? null;

        if (is_string($edition)) {
            app(LanguagePrefix::class)->use($edition);
        }
    }

    /** @param  ComponentContext  $context */
    public function dehydrate($context): void
    {
        $edition = app(LanguagePrefix::class)->current();

        if ($edition !== null) {
            $context->addMemo(LanguagePrefix::MEMO, $edition);
        }
    }
}
