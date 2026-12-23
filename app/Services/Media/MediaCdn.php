<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Models\MediaStore;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;

/**
 * The CDN in front of the site's store, asked to forget files it may have
 * kept: one hidden or erased would go on answering at the media address for as
 * long as it is allowed to keep it. Cloudflare's, while the site keeps its
 * media at R2; this server's own disk has none in front of it.
 */
final readonly class MediaCdn
{
    private const string API = 'https://api.cloudflare.com/client/v4/zones/';

    /** As many addresses as Cloudflare takes at once. */
    private const int AT_ONCE = 100;

    public function __construct(
        private ProjectSettingsManager $settings,
    ) {}

    /**
     * @param  list<string>  $paths  public files' paths, whether or not it has them
     *
     * @throws RuntimeException when it could not be asked, or refused
     */
    public function forget(array $paths): void
    {
        $address = $this->settings->current()->mediaUrl();

        if ($paths === [] || $address === null || $this->settings->current()->mediaStore() !== MediaStoreProvider::CloudflareR2) {
            return;
        }

        $cdn = MediaStore::query()->where('provider', MediaStoreProvider::CloudflareR2)->first()?->readableCredentials()['cdn'] ?? null;

        if ($cdn === null) {
            throw new RuntimeException('Cloudflare can’t be asked to forget a file: the store has no key for its cache.');
        }

        foreach (array_chunk(array_values(array_unique($paths)), self::AT_ONCE) as $some) {
            $problem = self::problemForgetting(array_map(fn (string $path): string => "{$address}/{$path}", $some), $cdn['zone'], $cdn['token']);

            if ($problem !== null) {
                throw new RuntimeException("Cloudflare did not forget a file: {$problem}");
            }
        }
    }

    /**
     * What Cloudflare says against forgetting the addresses; null when it does.
     *
     * @param  list<string>  $addresses
     */
    public static function problemForgetting(array $addresses, string $zone, #[SensitiveParameter] string $token): ?string
    {
        try {
            $response = Http::withToken($token)->connectTimeout(5)->timeout(15)->withoutRedirecting()
                ->post(self::API.rawurlencode($zone).'/purge_cache', ['files' => $addresses]);
        } catch (ConnectionException) {
            return 'it does not answer.';
        }

        if ($response->json('success') === true) {
            return null;
        }

        $said = $response->json('errors.0.message');

        return is_string($said) && $said !== '' ? $said : "HTTP {$response->status()}.";
    }
}
