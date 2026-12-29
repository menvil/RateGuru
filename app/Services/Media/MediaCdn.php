<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Jobs\ForgetMediaAddressesJob;
use App\Models\MediaStore;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\SiteOrigin;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The CDN in front of the site's store, asked to forget files it may have
 * kept: one hidden or erased would go on answering at the media address for as
 * long as it is allowed to keep it. Cloudflare's, once R2 is connected with a
 * zone and a token for its cache; this server's own disk has none in front of
 * it.
 *
 * It is asked before the site keeps its media at R2 as well: the address leads
 * there by then, since the site may choose the store only after it does.
 */
final readonly class MediaCdn
{
    private const string API = 'https://api.cloudflare.com/client/v4/zones/';

    /** As many addresses as Cloudflare takes at once, each named twice (named()). */
    private const int AT_ONCE = 50;

    public function __construct(
        private ProjectSettingsManager $settings,
    ) {}

    /**
     * @param  list<string>  $paths  public files' paths, whether or not it has them
     * @param  string|null  $at  the address they were served from; the media address of now when null
     *
     * @throws RuntimeException when it could not be asked, or refused, while the site keeps its media behind it
     */
    public function forget(array $paths, ?string $at = null): void
    {
        $settings = $this->settings->current();
        $address = $at ?? $settings->mediaUrl();
        $behindIt = $settings->mediaStore() === MediaStoreProvider::CloudflareR2;
        $cdn = $paths === [] || $address === null ? null : self::keptWith(MediaStore::query()->where('provider', MediaStoreProvider::CloudflareR2)->first());

        if ($paths === [] || $address === null || ($cdn === null && ! $behindIt)) {
            return;
        }

        if ($cdn === null) {
            throw new RuntimeException('Cloudflare can’t be asked to forget a file: the store has no key for its cache.');
        }

        foreach (array_chunk(array_values(array_unique($paths)), self::AT_ONCE) as $some) {
            $problem = self::problemForgetting(array_map(fn (string $path): string => "{$address}/{$path}", $some), $cdn['zone'], $cdn['token']);

            if ($problem !== null && $behindIt) {
                throw new RuntimeException("Cloudflare did not forget a file: {$problem}");
            }

            if ($problem !== null) {
                // The address may not be Cloudflare's yet, or not any more: then it has nothing of it, and nothing waits for it.
                Log::warning('Cloudflare was asked to forget a file the site does not keep behind it, and did not.', ['problem' => $problem]);
            }
        }
    }

    /**
     * The same, asked again in the background until it does: whoever deleted
     * the files may not find their addresses a second time.
     *
     * @param  list<string>  $paths
     * @return Throwable|null what kept it from forgetting them now
     */
    public function forgetOrLater(array $paths): ?Throwable
    {
        try {
            $this->forget($paths);

            return null;
        } catch (Throwable $exception) {
            $this->forgetLater($paths);

            return $exception;
        }
    }

    /**
     * The same, asked in the background only, and again there until it does:
     * for files nothing waits on, so that what the worker has next — another
     * picture to hide — does not wait on Cloudflare either. A batch the queue
     * does not take is reported.
     *
     * @param  list<string>  $paths
     */
    public function forgetLater(array $paths): void
    {
        // Of the address of now: by then it may be another, and this one still has them.
        $at = $this->settings->current()->mediaUrl();

        foreach (array_chunk(array_values(array_unique($paths)), self::AT_ONCE) as $some) {
            rescue(fn () => ForgetMediaAddressesJob::dispatch($some, $at));
        }
    }

    /** What keeps an address the site's media would be served from out of its reach; null while nothing is behind it. */
    public function problem(string $address): ?string
    {
        $cdn = $this->settings->current()->mediaStore() === MediaStoreProvider::CloudflareR2
            ? self::keptWith(MediaStore::query()->where('provider', MediaStoreProvider::CloudflareR2)->first())
            : null;

        return $cdn === null ? null : self::problemAt($address, $cdn);
    }

    /**
     * What Cloudflare would say against forgetting a file of the address: a
     * wrong zone, or a token that may not. Asked with a path nothing is at.
     *
     * @param  array{zone: string, token: string}  $cdn
     */
    public static function problemAt(string $address, #[SensitiveParameter] array $cdn): ?string
    {
        $problem = self::problemForgetting(["{$address}/media/connection-check.txt"], $cdn['zone'], $cdn['token']);

        return $problem === null ? null : "Cloudflare’s cache for {$address}: {$problem}";
    }

    /** @return array{zone: string, token: string}|null the zone and the token its connection was given */
    public static function keptWith(?MediaStore $store): ?array
    {
        return $store?->readableCredentials()['cdn'] ?? null;
    }

    /**
     * What Cloudflare says against forgetting the addresses; null when it does.
     *
     * @param  list<string>  $addresses
     */
    private static function problemForgetting(array $addresses, string $zone, #[SensitiveParameter] string $token): ?string
    {
        try {
            $response = Http::withToken($token)->connectTimeout(5)->timeout(15)->withoutRedirecting()
                ->post(self::API.rawurlencode($zone).'/purge_cache', ['files' => self::named($addresses)]);
        } catch (ConnectionException) {
            return 'it does not answer.';
        }

        if ($response->json('success') === true) {
            return null;
        }

        $said = $response->json('errors.0.message');

        return is_string($said) && $said !== '' ? $said : "HTTP {$response->status()}.";
    }

    /**
     * Each address twice: Cloudflare keeps what a page of the site read of a
     * picture, to share it, apart from what the picture's own address gave.
     *
     * @param  list<string>  $addresses
     * @return list<string|array{url: string, headers: array{Origin: string}}>
     */
    private static function named(array $addresses): array
    {
        $origin = SiteOrigin::current();

        return [...$addresses, ...array_map(fn (string $address): array => ['url' => $address, 'headers' => ['Origin' => $origin]], $addresses)];
    }
}
