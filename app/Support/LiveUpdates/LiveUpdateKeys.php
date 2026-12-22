<?php

namespace App\Support\LiveUpdates;

/**
 * This site's keys to the host's live-updates service, derived from its APP_KEY exactly as the service's installer
 * derives them (infrastructure/live-updates/host/render-sites.php), so nobody creates or copies a secret. The key is
 * public: every page that connects names it. The secret never leaves the server.
 */
final readonly class LiveUpdateKeys
{
    private function __construct(
        public string $key,
        #[\SensitiveParameter] public string $secret,
    ) {}

    /** @param  string  $appKey  APP_KEY as the environment file holds it, its `base64:` included */
    public static function of(#[\SensitiveParameter] string $appKey): self
    {
        return new self(
            substr(bin2hex(hash_hkdf('sha256', $appKey, 32, 'live updates: key')), 0, 20),
            bin2hex(hash_hkdf('sha256', $appKey, 32, 'live updates: secret')),
        );
    }
}
