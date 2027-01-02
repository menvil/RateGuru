<?php

namespace App\Support\Games\Play;

use App\Enums\ShareProvider;
use App\Support\Games\Snapshot\SnapshotProfile;
use App\Support\Sharing\ShareMetadata;
use App\Support\Sharing\ShareUrlBuilder;
use Closure;

/**
 * What a game's result — or a title a Duel's fight won — says when shared,
 * and the links each provider takes it to: the profile's own share text, or
 * the site's, with the profile and the game put in; through the site's own
 * address where a provider goes by it, so the share is counted, or straight
 * to the provider in a preview and wherever there is no such address.
 */
final class GameShare
{
    /** The providers a result is shared to, in the order the row shows them. */
    public const PROVIDERS = [ShareProvider::X, ShareProvider::Facebook, ShareProvider::WhatsApp, ShareProvider::Telegram, ShareProvider::Email];

    public static function text(SnapshotProfile $profile, string $locale, string $gameTitle): string
    {
        $own = $profile->shareText->in($locale);

        return strtr($own !== '' ? $own : (string) __('games.play.share_default'), ['{profile}' => $profile->name->in($locale), '{game}' => $gameTitle]);
    }

    /**
     * Each provider's link, those switched off in config left out.
     *
     * @param  Closure(ShareProvider): ?string  $through  the site's own address a provider goes by, or null for none
     * @param  list<string>|null  $only  the providers a step chose; null for all
     * @return list<array{provider: string, label: string, url: string|null}>
     */
    public static function links(ShareMetadata $metadata, bool $direct, Closure $through, ?array $only = null): array
    {
        $links = [];

        foreach (self::PROVIDERS as $provider) {
            if (($only !== null && ! in_array($provider->value, $only, true)) || ! config("share.providers.{$provider->value}.enabled", true)) {
                continue;
            }

            $counted = ! $direct && $provider->sharesThroughRedirect() ? $through($provider) : null;

            $links[] = [
                'provider' => $provider->value,
                'label' => __('games.play.share_'.$provider->value),
                'url' => $counted ?? app(ShareUrlBuilder::class)->build($provider, $metadata),
            ];
        }

        return $links;
    }
}
