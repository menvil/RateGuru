<?php

namespace App\Support\Push;

/**
 * Which addresses a subscription may point at: an https address on port
 * 443 at one of the known push services (config/push.php `services`), with
 * no user name or password and a host that is a name, not an IP. A browser
 * hands the address over, so this is what stands between a forged one and
 * the site making requests wherever it says; the request itself still goes
 * through UrlImportValidator, pinned to the address it checked.
 */
final readonly class PushServiceHosts
{
    public const int MAX_LENGTH = 2048;

    /** @param  list<string>  $services  hosts, or suffixes starting with a dot */
    public function __construct(private array $services) {}

    public static function fromConfig(): self
    {
        return new self(array_values(array_map('strval', (array) config('push.services', []))));
    }

    /**
     * An address as logs and error reports keep it: a push service's by its
     * host alone, since the rest is the token that reaches a device; any
     * other as it is.
     */
    public static function redacted(string $url, string $filtered = '[Filtered]'): string
    {
        if (! self::fromConfig()->allows($url)) {
            return $url;
        }

        return 'https://'.strtolower((string) parse_url($url, PHP_URL_HOST)).'/'.$filtered;
    }

    /**
     * The one spelling an address is kept and sent by — https, the host in
     * lower case, no port — so two spellings of one device's address are
     * never two subscriptions; null when it could not be a push service's.
     */
    public function canonical(string $endpoint): ?string
    {
        $host = $this->host($endpoint);

        if ($host === null || ! $this->allows($endpoint)) {
            return null;
        }

        $parts = (array) parse_url($endpoint);

        return 'https://'.$host.($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    public function allows(string $endpoint): bool
    {
        $host = $this->host($endpoint);

        if ($host === null) {
            return false;
        }

        foreach ($this->services as $service) {
            $service = strtolower($service);

            if (str_starts_with($service, '.') ? str_ends_with($host, $service) && strlen($host) > strlen($service) : $host === $service) {
                return true;
            }
        }

        return false;
    }

    /** The host of an address that could be a push service's at all — https, port 443, a name — or null. */
    public function host(string $endpoint): ?string
    {
        if ($endpoint === '' || strlen($endpoint) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f]/', $endpoint) === 1) {
            return null;
        }

        $parts = parse_url($endpoint);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }

        if (isset($parts['port']) && $parts['port'] !== 443) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || preg_match('/\A[a-z0-9.-]+\z/', $host) !== 1) {
            return null;
        }

        return $host;
    }
}
