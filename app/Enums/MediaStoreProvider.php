<?php

namespace App\Enums;

/**
 * Where the site's pictures and video can be kept (docs/architecture/media.md,
 * "Stores"): this server's own disk, or one of the cloud services spoken to
 * over S3. Each service gives its endpoint in its own panel; what may be
 * typed is held to the service's own hosts, so the site never sends a key or
 * a file anywhere else.
 */
enum MediaStoreProvider: string
{
    case Server = 'server';
    case CloudflareR2 = 'r2';
    case Bunny = 'bunny';
    case BackblazeB2 = 'b2';

    /** @return list<self> the services an administrator connects with a key */
    public static function services(): array
    {
        return [self::CloudflareR2, self::Bunny, self::BackblazeB2];
    }

    public function label(): string
    {
        return match ($this) {
            self::Server => 'This server',
            self::CloudflareR2 => 'Cloudflare R2',
            self::Bunny => 'Bunny Storage',
            self::BackblazeB2 => 'Backblaze B2',
        };
    }

    /** What the service calls the place files are put in. */
    public function placeName(): string
    {
        return $this === self::Bunny ? 'storage zone' : 'bucket';
    }

    /**
     * Whether each place has a key of its own: a Bunny storage zone is
     * reached by its name and its own password, while one key of the others
     * reaches both buckets.
     */
    public function hasAKeyForEachPlace(): bool
    {
        return $this === self::Bunny;
    }

    /** Whether the site can ask the CDN in front of it to forget a file (App\Services\Media\MediaCdn). */
    public function hasACdnThatForgets(): bool
    {
        return $this === self::CloudflareR2;
    }

    public function exampleEndpoint(): string
    {
        return match ($this) {
            self::Server => '',
            self::CloudflareR2 => 'https://<account ID>.r2.cloudflarestorage.com',
            self::Bunny => 'https://de-s3.storage.bunnycdn.com',
            self::BackblazeB2 => 'https://s3.eu-central-003.backblazeb2.com',
        };
    }

    /**
     * The endpoint as the site keeps it — the scheme and the host alone, since
     * R2's panel gives it with a bucket after it — or null when it is not one
     * of this service's.
     */
    public function endpoint(string $typed): ?string
    {
        $url = parse_url(trim($typed));

        if (! is_array($url) || ($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['port']) || isset($url['query']) || isset($url['fragment'])) {
            return null;
        }

        $host = strtolower($url['host'] ?? '');

        return $this->regionIn($host) === null ? null : "https://{$host}";
    }

    /** The region its requests are signed for, read from an endpoint of this service. */
    public function region(string $endpoint): string
    {
        return $this->regionIn((string) parse_url($endpoint, PHP_URL_HOST)) ?? 'auto';
    }

    private function regionIn(string $host): ?string
    {
        // R2 signs for "auto" wherever the bucket is; an EU bucket has a host of its own.
        return match ($this) {
            self::Server => null,
            self::CloudflareR2 => preg_match('/^[0-9a-f]{32}(\.[a-z]+)?\.r2\.cloudflarestorage\.com$/D', $host) === 1 ? 'auto' : null,
            self::Bunny => preg_match('/^([a-z]{2,4})-s3\.storage\.bunnycdn\.com$/D', $host, $found) === 1 ? $found[1] : null,
            self::BackblazeB2 => preg_match('/^s3\.([a-z]{2}-[a-z]+-[0-9]{3})\.backblazeb2\.com$/D', $host, $found) === 1 ? $found[1] : null,
        };
    }
}
