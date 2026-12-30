<?php

namespace App\Actions\Import;

use App\Exceptions\Abuse\RateLimitExceededException;
use App\Exceptions\Import\MediaLinkRefusedException;
use App\Exceptions\Import\UnsafeImportUrlException;
use App\Exceptions\Import\UrlImportDisabledException;
use App\Models\User;
use App\Services\Media\Exceptions\MediaToolInterruptedException;
use App\Services\Media\Exceptions\MediaToolTimedOutException;
use App\Services\Media\Exceptions\MediaToolUnavailableException;
use App\Support\AbuseGuards\ActionRateLimiter;
use App\Support\AbuseGuards\RateLimitKey;
use App\Support\Import\BlockedImportDomains;
use App\Support\Import\FacebookShareLink;
use App\Support\Import\ImportProviderDetector;
use App\Support\Import\SafeImportHttpClient;
use App\Support\Import\UrlImportValidator;
use App\Support\Import\YtDlp;
use App\Support\Import\YtDlpProbeException;
use App\Support\Import\YtDlpProbeResult;
use App\Support\Import\YtDlpSites;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Decides what a link given to the upload form brings
 * (docs/architecture/media.md, "Posting from a link"):
 *
 *   a picture's link          the picture, fetched as it always was
 *   a video file's link       the video, downloaded once the post exists
 *   a post on X               its video or GIF, otherwise its photo (its own
 *                             reader, which takes X's video best)
 *   any other page            asked of yt-dlp first (YtDlpSites), one rule
 *                             for every site, by what yt-dlp says:
 *                               a video        the video, its length read now
 *                               no video, or a site it does not know
 *                                              its picture (Open Graph), or
 *                                              the link tried as a picture's
 *                               a site it knows but could not read
 *                                              refused, to try again — never
 *                                              its poster posted for its video
 *
 * Counted against the author's link imports before anything is fetched.
 * The form keeps the validation of the field and what the author is told.
 */
final class ResolveMediaLinkAction
{
    /** The sites whose post is where a picture came from, named as the post's source. */
    private const array SOURCE_PROVIDERS = ['x', 'instagram', 'facebook', 'pinterest'];

    public function __construct(
        private readonly ImportProviderDetector $detector,
        private readonly YtDlpSites $sites,
    ) {}

    /**
     * @throws MediaLinkRefusedException for a reason the author can act on
     * @throws RateLimitExceededException
     * @throws UrlImportDisabledException
     * @throws UnsafeImportUrlException
     */
    public function handle(User $author, string $url): ResolvedMediaLink
    {
        // A site the administrators blocked is said so as the link is pasted,
        // a picture's link too — which is otherwise fetched only on submit.
        self::assertLinkAllowed(app(BlockedImportDomains::class), $url);

        $url = $this->atItsReader(self::fullLink($url));

        app(ActionRateLimiter::class)->hitOrFail(
            key: RateLimitKey::userAction('link-import', $author),
            maxAttempts: (int) config('rate_limits.link_import.max_attempts'),
            decaySeconds: (int) config('rate_limits.link_import.decay_seconds'),
            message: __('ui.rate_limit.uploading'),
        );

        // A Facebook share link is read as the page it leads to a server can
        // read: its post's reel (FacebookShareLink). Counted above, so asking
        // where it leads costs no read the author was not counted for.
        if (FacebookShareLink::is($url)) {
            $url = $this->facebookShareTarget($url) ?? $url;
        }

        $provider = $this->detector->detect($url);

        if ($provider === 'direct_image') {
            return new ResolvedMediaLink($url, null, null, previewImageUrl: $url);
        }

        // A link to a video file goes to the plain download, whatever site
        // serves it; any other page on one of yt-dlp's sites is asked first,
        // through that site's extractor alone — over https, a page given over
        // plain http too: one with no video goes on as it was given.
        $asked = self::overHttps($url);
        $extractor = $provider === 'direct_video' ? null : $this->sites->extractorFor($asked);
        $pageVideo = $extractor === null ? null : $this->pageVideo($author, $asked);

        if ($pageVideo !== null) {
            $maxSeconds = (int) config('uploads.videos.max_duration_seconds');

            // Refused here when the site says it is too long. A length it does
            // not say (an Instagram reel read from its page) is held to the
            // limit once the file is there: processing refuses a longer one
            // and tells the author, and the download is capped in size.
            if ($pageVideo->durationSeconds !== null && $pageVideo->durationSeconds > $maxSeconds) {
                throw MediaLinkRefusedException::tooLong($maxSeconds);
            }

            return new ResolvedMediaLink(null, $asked, self::withoutQuery($asked), previewImageUrl: $pageVideo->thumbnail, durationSeconds: $pageVideo->durationSeconds, pageUrl: $pageVideo->pageUrl);
        }

        // No video on the page, or a site yt-dlp does not know: the link
        // goes on as any link.
        $preview = app(ImportFromUrlAction::class)->handle($url);
        $videoUrl = $preview->videoUrl;

        // The site refused this server the page: its file is to be uploaded instead.
        if ($preview->refusedByTheSite) {
            throw MediaLinkRefusedException::siteRefusing();
        }

        // A page that did not show its own picture — an error page, the
        // site's home page in its place — is said so, not tried as one.
        if ($provider === 'open_graph' && $videoUrl === null && ! $preview->isSupported()) {
            throw MediaLinkRefusedException::nothingToTake();
        }

        // A link that names no file and is no known site's post may still be
        // a picture's (an image CDN's, "copy image address"): with nothing
        // else to take, it is tried as one, as it always was.
        $imageUrl = $videoUrl === null ? ($preview->imageUrl ?? ($provider === 'open_graph' ? $url : null)) : null;

        if ($videoUrl === null && $imageUrl === null) {
            throw MediaLinkRefusedException::nothingToTake();
        }

        // Refused here when the site says the video is too long — a post on X
        // does — as for a page yt-dlp reads, rather than once it is fetched.
        $videoSeconds = $videoUrl === null ? null : $preview->videoSeconds;
        $maxSeconds = (int) config('uploads.videos.max_duration_seconds');

        if ($videoSeconds !== null && $videoSeconds > $maxSeconds) {
            throw MediaLinkRefusedException::tooLong($maxSeconds);
        }

        return new ResolvedMediaLink(
            $imageUrl,
            $videoUrl,
            in_array($provider, self::SOURCE_PROVIDERS, true) ? self::withoutQuery($url) : null,
            // A picture shows as itself; a video by its post's still, where it has one.
            previewImageUrl: $imageUrl ?? $preview->imageUrl,
            durationSeconds: $videoSeconds,
        );
    }

    /**
     * A link its preview already read, taken on submit as it came to: held
     * to the rules as they are now — a site blocked since, the link's or its
     * video's, is blocked for it too — but neither read nor counted against
     * the author's link imports again.
     *
     * @throws UnsafeImportUrlException
     */
    public function previewed(string $url, ResolvedMediaLink $resolved): ResolvedMediaLink
    {
        $blocked = app(BlockedImportDomains::class);

        self::assertLinkAllowed($blocked, $url);

        if ($resolved->videoUrl !== null) {
            $blocked->assertAllowed($resolved->videoUrl);
        }

        // And the page yt-dlp said the video is on: an embedded YouTube
        // video's is YouTube's.
        if ($resolved->pageUrl !== null) {
            $blocked->assertAllowed($resolved->pageUrl);
        }

        return $resolved;
    }

    /**
     * The video yt-dlp finds on a page of one of its sites, or null for a
     * page with no video. yt-dlp unable to answer is a refusal to try later.
     * URL imports must be on, and the link a public address, before yt-dlp is
     * given it.
     *
     * @throws RateLimitExceededException when the author's or the host's probes are all in use
     * @throws MediaLinkRefusedException when yt-dlp knows the site but could not read the page, or found a carousel with a video
     */
    private function pageVideo(User $author, string $url): ?YtDlpProbeResult
    {
        if (! app(ProjectSettingsManager::class)->featureEnabled('allow_url_imports')) {
            throw new UrlImportDisabledException;
        }

        app(UrlImportValidator::class)->validate($url);

        // A probe holds a web worker while the author waits: one per author,
        // and only as many on the host at once as import.ytdlp.probe_slots,
        // so a few accounts cannot take every worker the site has.
        $mine = self::probeLock('ytdlp-probe:user:'.$author->id);
        $slot = $mine->get() ? self::probeSlot() : null;

        if ($slot === null) {
            $mine->release();

            throw RateLimitExceededException::make(__('ui.rate_limit.uploading'), 30);
        }

        try {
            $video = app(YtDlp::class)->probe($url);

            // The page the video is on may be another site's — a YouTube
            // video embedded in an allowed page: a blocked one is refused
            // here, before anything of it is downloaded.
            if ($video?->pageUrl !== null) {
                app(BlockedImportDomains::class)->assertAllowed($video->pageUrl);
            }

            return $video;
        } catch (YtDlpProbeException $exception) {
            // Not "no video": a carousel with one among its photos, or a
            // page of a site yt-dlp knows that it could not read — never
            // posted as its picture.
            throw match (true) {
                $exception->carouselWithVideo => MediaLinkRefusedException::carouselWithVideo(),
                $exception->refused => MediaLinkRefusedException::siteRefusing(),
                default => MediaLinkRefusedException::couldNotRead(),
            };
        } catch (MediaToolTimedOutException|MediaToolUnavailableException|MediaToolInterruptedException $exception) {
            // yt-dlp could not answer — never the same as "this page has no
            // video": an Instagram reel would otherwise go on as its poster.
            report($exception);

            throw MediaLinkRefusedException::couldNotRead();
        } finally {
            $slot->release();
            $mine->release();
        }
    }

    /** A free one of the host's probe slots, held, or null when all are taken. */
    private static function probeSlot(): ?Lock
    {
        for ($slot = 1; $slot <= max(1, (int) config('import.ytdlp.probe_slots')); $slot++) {
            $lock = self::probeLock("ytdlp-probe:slot:{$slot}");

            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /** A lock on the database store, which every web worker on every host shares. */
    private static function probeLock(string $key): Lock
    {
        $store = Cache::store('database')->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The "database" cache store does not support locks.');
        }

        return $store->lock($key, 30);
    }

    /**
     * A link held to the blocked sites as it was pasted and as it is read: a
     * youtu.be link is YouTube's, and youtu.be's too, should that alone be
     * blocked.
     *
     * @throws UnsafeImportUrlException
     */
    private static function assertLinkAllowed(BlockedImportDomains $blocked, string $url): void
    {
        $blocked->assertAllowed(trim($url));
        $blocked->assertAllowed(self::fullLink(trim($url)));
    }

    /**
     * Where a Facebook share link leads, as the page yt-dlp is to read, or
     * null — the link then read as it is: when it cannot be asked, or leads
     * nowhere this knows. Asked with imports switched on alone, through the
     * client every import goes through, which refuses the share link itself
     * as it refuses any address it may not fetch. A target this does not
     * know is logged, so a change of Facebook's shows.
     */
    private function facebookShareTarget(string $url): ?string
    {
        if (! app(ProjectSettingsManager::class)->featureEnabled('allow_url_imports')) {
            throw new UrlImportDisabledException;
        }

        try {
            $target = app(SafeImportHttpClient::class)->redirectTarget($url);
        } catch (UnsafeImportUrlException $exception) {
            throw $exception;
        } catch (Throwable) {
            return null;
        }

        $readable = FacebookShareLink::readable($target);

        if ($readable === null) {
            Log::warning('ResolveMediaLinkAction: a Facebook share link led nowhere it knows.', [
                'path' => $target === null ? null : parse_url($target, PHP_URL_PATH),
            ]);
        }

        return $readable;
    }

    /**
     * A short link as the page it stands for: youtu.be/ID — what YouTube's
     * Share button gives — is the watch page of that video, which YouTube's
     * own extractor reads; its query (a share token, a start time) goes. Any
     * other link as it is.
     */
    private static function fullLink(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (in_array($scheme, ['http', 'https'], true) && in_array($host, ['youtu.be', 'www.youtu.be'], true)
            && preg_match('#^/([A-Za-z0-9_-]{11})/?$#', (string) parse_url($url, PHP_URL_PATH), $match) === 1) {
            return 'https://www.youtube.com/watch?v='.$match[1];
        }

        return $url;
    }

    /**
     * A link over plain http to a site with a reader of its own — a post's on
     * a social site, a page of yt-dlp's named ones — as its https address,
     * which is the only one those readers take: otherwise the video's poster
     * would be posted for it. Any other link as it is.
     */
    private function atItsReader(string $url): string
    {
        $secure = self::overHttps($url);

        return in_array($this->detector->detect($url), self::SOURCE_PROVIDERS, true) || $this->sites->isNamed($this->sites->extractorFor($secure))
            ? $secure
            : $url;
    }

    /** The https address of a link over plain http on a usual port, 443 too; any other link as it is. */
    private static function overHttps(string $url): string
    {
        return (string) preg_replace('~^http://([^/?#:]+)(?::0*(?:80|443))?(?=[/?#]|$)~i', 'https://$1', $url);
    }

    /** Where it came from, without its query: it may carry a token or tracking, never meant to be public. */
    private static function withoutQuery(string $url): ?string
    {
        $bare = strtok($url, '?#') ?: null;

        // A watch page is the video only with its v — YouTube's, and
        // Facebook's, which a share link may be read as; nothing else of the
        // query is kept.
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = $bare === null ? null : parse_url($bare, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $v = is_string($query['v'] ?? null) ? $query['v'] : '';

        $youTube = ($host === 'youtube.com' || str_ends_with($host, '.youtube.com')) && $path === '/watch'
            && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $v) === 1;
        $facebook = ($host === 'facebook.com' || str_ends_with($host, '.facebook.com')) && in_array($path, ['/watch', '/watch/'], true)
            && preg_match('/^\d{5,25}$/', $v) === 1;

        return $youTube || $facebook ? $bare.'?v='.$v : $bare;
    }
}
