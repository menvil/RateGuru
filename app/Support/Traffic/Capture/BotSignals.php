<?php

namespace App\Support\Traffic\Capture;

/**
 * Cheap signs that a hit is not a person, as bits of a visit's bot_flags:
 * a crawler or link-preview User-Agent, a prefetch or prerender, a headless
 * browser, a request without the headers every browser sends, a burst
 * from one address (set by the click recorder), an address on a hosting,
 * cloud or VPN provider's network (set from the networks' database), a page
 * not opened as one (ofPage()), and Client Hints that contradict the
 * User-Agent. Flags mark a visit; only the crawler bit keeps an unpaid visit
 * from being recorded at all.
 */
final class BotSignals
{
    public const int CRAWLER = 1;

    public const int PREFETCH = 2;

    public const int HEADLESS = 4;

    public const int NO_BROWSER_HEADERS = 8;

    public const int BURST = 16;

    /** Set from the address's network, not the request: a hosting, cloud or VPN provider's (RequestSignals). */
    public const int DATACENTER = 32;

    /** Set from the request for the page alone (ofPage()): a script's fetch, an image, a frame. */
    public const int NOT_A_PAGE = 64;

    public const int HINTS_MISMATCH = 128;

    /** @var array<int, string> each flag as the admin names it, in the order it is listed */
    public const array WORDS = [
        self::CRAWLER => 'Crawler or link preview',
        self::PREFETCH => 'Prefetch',
        self::HEADLESS => 'Headless browser',
        self::NO_BROWSER_HEADERS => 'No browser headers',
        self::BURST => 'Burst from one address',
        self::DATACENTER => 'Datacenter or VPN network',
        self::NOT_A_PAGE => 'Not opened as a page',
        self::HINTS_MISMATCH => 'Client hints not of its User-Agent',
    ];

    // "bot" as a word or the end of a crawler's name (Googlebot, bingbot/2.0) — not inside a phone's brand such as CUBOT.
    private const string CRAWLER_AGENT = '/(?<!cu)bot\b|bot\/|crawl|spider|slurp|preview|fetch|scrap|monitor|curl|wget|python|java\/|go-http|httpclient|okhttp|facebookexternalhit|whatsapp|telegram|discord|skype|embedly|headlesschrome/i';

    /** @param  array<string, string|null>  $headers  lower-case header name => value */
    public static function of(?string $userAgent, array $headers): int
    {
        $flags = 0;
        $agent = $userAgent ?? '';

        if ($agent !== '' && preg_match(self::CRAWLER_AGENT, $agent) === 1) {
            $flags |= self::CRAWLER;
        }

        foreach (['sec-purpose', 'purpose', 'x-moz', 'x-purpose'] as $name) {
            if (str_contains(strtolower((string) ($headers[$name] ?? '')), 'prefetch') || str_contains(strtolower((string) ($headers[$name] ?? '')), 'preview')) {
                $flags |= self::PREFETCH;
            }
        }

        if (stripos($agent, 'HeadlessChrome') !== false || stripos((string) ($headers['sec-ch-ua'] ?? ''), 'HeadlessChrome') !== false) {
            $flags |= self::HEADLESS;
        }

        $chromium = preg_match('/Chrome\/\d+/', $agent) === 1 && stripos($agent, 'Edg/') === false && stripos($agent, 'OPR/') === false;

        // Chromium sends its hints and the request's purpose (Sec-Fetch-Mode) with every request to a secure site.
        if ($agent === '' || trim((string) ($headers['accept-language'] ?? '')) === ''
            || ($chromium && (trim((string) ($headers['sec-ch-ua'] ?? '')) === '' || trim((string) ($headers['sec-fetch-mode'] ?? '')) === ''))) {
            $flags |= self::NO_BROWSER_HEADERS;
        }

        if ($agent !== '' && self::hintsContradict($agent, $headers)) {
            $flags |= self::HINTS_MISMATCH;
        }

        return $flags;
    }

    /**
     * What only the request for a page itself can show: a browser opening a
     * page asks for it as a navigation (Sec-Fetch-Mode: navigate) of a
     * document of its own (Sec-Fetch-Dest: document). A script's fetch, an
     * image or a frame asks otherwise. So does a wire:navigate move, which
     * fetches the page from the site's own page — and is one. A browser that
     * sends neither header says nothing here (of() marks a Chromium one).
     *
     * @param  array<string, string|null>  $headers  lower-case header name => value
     */
    public static function ofPage(array $headers): int
    {
        $mode = strtolower(trim((string) ($headers['sec-fetch-mode'] ?? '')));
        $dest = strtolower(trim((string) ($headers['sec-fetch-dest'] ?? '')));

        if (($headers['x-livewire-navigate'] ?? null) !== null && strtolower(trim((string) ($headers['sec-fetch-site'] ?? ''))) === 'same-origin') {
            return 0;
        }

        return ($mode !== '' && $mode !== 'navigate') || ($dest !== '' && $dest !== 'document') ? self::NOT_A_PAGE : 0;
    }

    /**
     * The flags a visit carries, as the admin names them.
     *
     * @return list<string>
     */
    public static function words(int $flags): array
    {
        return array_values(array_filter(self::WORDS, fn (int $flag): bool => ($flags & $flag) !== 0, ARRAY_FILTER_USE_KEY));
    }

    public static function isCrawler(int $flags): bool
    {
        return ($flags & self::CRAWLER) !== 0;
    }

    /**
     * Whether the browser's Client Hints say another browser than its
     * User-Agent does — as a real Chrome whose User-Agent a script set
     * gives away: hints from one that names itself a browser that sends
     * none (Safari, Firefox, anything on iOS); another major version of
     * Chromium; another system; or a phone's User-Agent from a browser whose
     * hints say it is none, or the other way round. A phone asking for the
     * desktop site sends a Linux User-Agent with its Android hints. A hint
     * missing, or the system "Unknown", says nothing.
     *
     * @param  array<string, string|null>  $headers
     */
    private static function hintsContradict(string $agent, array $headers): bool
    {
        $brands = trim((string) ($headers['sec-ch-ua'] ?? ''));
        $platform = strtolower(trim((string) ($headers['sec-ch-ua-platform'] ?? ''), " \t\""));
        $mobile = trim((string) ($headers['sec-ch-ua-mobile'] ?? ''));

        if ($brands === '' && $platform === '' && $mobile === '') {
            return false;
        }

        if (preg_match('/Chrome\/(\d+)/', $agent, $chrome) !== 1 || preg_match('/iPhone|iPad|iPod/i', $agent) === 1) {
            return true;
        }

        if (preg_match('/"Chromium";\s*v="(\d+)/', $brands, $chromium) === 1 && $chromium[1] !== $chrome[1]) {
            return true;
        }

        $systems = match (true) {
            stripos($agent, 'Android') !== false => ['android'],
            stripos($agent, 'Windows') !== false => ['windows'],
            // A Googlebook, a laptop running Android, names itself ChromeOS.
            stripos($agent, 'CrOS') !== false => ['chrome os', 'chromium os', 'android'],
            stripos($agent, 'Macintosh') !== false || stripos($agent, 'Mac OS X') !== false => ['macos'],
            stripos($agent, 'Linux') !== false => ['linux', 'android'],
            default => null,
        };

        if ($systems !== null && $platform !== '' && $platform !== 'unknown' && ! in_array($platform, $systems, true)) {
            return true;
        }

        $phone = preg_match('/\bMobile\b/', $agent) === 1;
        // A desktop by its User-Agent, or by its hints: a phone's say Android, a phone asking for the desktop site's too.
        $desktop = preg_match('/Windows|Macintosh|CrOS/', $agent) === 1 || in_array($platform, ['windows', 'macos', 'linux', 'chrome os', 'chromium os'], true);

        return ($mobile === '?0' && $phone) || ($mobile === '?1' && $desktop);
    }

    /** Whether a User-Agent is a crawler's or a link preview's, by itself. */
    public static function isCrawlerAgent(?string $userAgent): bool
    {
        return $userAgent !== null && $userAgent !== '' && preg_match(self::CRAWLER_AGENT, $userAgent) === 1;
    }
}
