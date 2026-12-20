<?php

namespace Tests\Browser\Support;

use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Services\Media\MediaVariantGenerator;
use App\Support\Media\ImageOrientationClassifier;
use Illuminate\Support\Facades\ParallelTesting;

/**
 * Synthetic post-image fixtures for media rendering browser tests.
 *
 * Dimensions are deliberately small (fast to generate/encode) but keep the
 * exact aspect ratio implied by their name, since these tests assert on
 * rendered aspect ratio, not resolution.
 *
 * Pest's browser driver serves the app in-process, and for any request path
 * that isn't handled by Laravel routing it first checks
 * file_exists(public_path($path)) and serves it directly from disk (see
 * Pest\Browser\Drivers\LaravelHttpServer::handleRequest). Fixtures are
 * written straight under public/test-fixtures/ so they're reachable that way
 * with no dependency on the storage:link symlink existing — which it does
 * not in CI (the workflow never runs `artisan storage:link`), only on dev
 * machines that ran it during project setup. A dedicated filesystem disk is
 * registered at runtime pointing at that same directory, so the written file
 * has a real disk + path identity a MediaAsset can reference — no
 * Storage::fake (also invisible to that fast path) and no upload pipeline
 * involved. Call cleanup() after each test that uses write().
 *
 * Usage in browser tests:
 *   'image_asset_id' => ImageFixtures::write(...ImageFixtures::PORTRAIT_9X16)->id,
 */
final class ImageFixtures
{
    /** @var array{0:int,1:int} */
    public const PORTRAIT_9X16 = [360, 640];

    /** @var array{0:int,1:int} */
    public const PORTRAIT_3X4 = [450, 600];

    // Landscape/panorama/square fixtures are sized larger than a typical feed
    // card width on purpose: they need to exceed the container so max-width:
    // 100% actually scales them down, exercising the "landscape uses the
    // available width" behavior instead of just rendering at natural size.
    /** @var array{0:int,1:int} */
    public const LANDSCAPE_16X9 = [1280, 720];

    /** @var array{0:int,1:int} */
    public const LANDSCAPE_3X2 = [1200, 800];

    /** @var array{0:int,1:int} */
    public const SQUARE = [1000, 1000];

    /** @var array{0:int,1:int} */
    public const PANORAMA = [1920, 640];

    /**
     * Namespaced per parallel-testing worker (CI runs `php artisan test
     * --parallel`) so cleanup() never deletes fixtures a sibling worker is
     * still using — each worker only ever touches its own subdirectory.
     */
    private static function worker(): string
    {
        return (string) (ParallelTesting::token() ?: 'main');
    }

    private static function directory(): string
    {
        return public_path('test-fixtures/'.self::worker());
    }

    private static function diskName(): string
    {
        return 'test_fixtures_'.self::worker();
    }

    /**
     * Registers this worker's fixture directory as a filesystem disk and
     * returns its name. Files on it are under public/, so the browser test
     * server hands them to the browser as it does the built assets: a test
     * that has the application store media of its own points
     * config('media.disks.public') here, and the pictures it uploads load.
     */
    public static function disk(): string
    {
        $directory = self::directory();

        if (! is_dir($directory)) {
            mkdir($directory, 0o755, true);
        }

        config()->set('filesystems.disks.'.self::diskName(), [
            'driver' => 'local',
            'root' => $directory,
            'url' => '/test-fixtures/'.self::worker(),
            'visibility' => 'public',
        ]);

        return self::diskName();
    }

    /**
     * Writes a synthetic fixture PNG under public/ and registers a
     * throwaway filesystem disk rooted at that same directory, then creates
     * and returns a MediaAsset (kind: post_image, unless asked otherwise)
     * with disk + path pointing at it.
     *
     * A textured fixture is a noisy gradient, like a photo to an encoder: a
     * flat one at an avatar's size makes an AVIF copy larger than its WebP,
     * which is not kept.
     */
    public static function write(int $width, int $height, MediaKind $kind = MediaKind::PostImage, bool $textured = false): MediaAsset
    {
        $diskName = self::disk();
        $directory = self::directory();

        $image = imagecreatetruecolor($width, $height);

        $background = imagecolorallocate($image, 88, 61, 158);
        imagefill($image, 0, 0, $background);

        if ($textured) {
            mt_srand($width * 10_000 + $height);

            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    imagesetpixel($image, $x, $y, imagecolorallocate($image, intdiv($x * 255, $width), intdiv($y * 255, $height), 128 + mt_rand(-40, 40)));
                }
            }
        }

        $accent = imagecolorallocate($image, 247, 197, 92);
        imagefilledrectangle($image, 0, 0, (int) ($width / 5), (int) ($height / 5), $accent);

        $filename = 'fixture-'.$width.'x'.$height.'-'.bin2hex(random_bytes(4)).'.png';
        $path = $directory.'/'.$filename;
        imagepng($image, $path);
        imagedestroy($image);

        return MediaAsset::create([
            'kind' => $kind,
            'disk' => $diskName,
            'path' => $filename,
            'original_filename' => $filename,
            'mime_type' => 'image/png',
            'extension' => 'png',
            'byte_size' => filesize($path) ?: 0,
            'width' => $width,
            'height' => $height,
            'aspect_ratio' => round($width / $height, 6),
            'orientation' => app(ImageOrientationClassifier::class)->classify($width, $height),
            'status' => MediaStatus::Ready,
            'visibility' => MediaVisibility::Public,
        ]);
    }

    /**
     * Same as write(), but also synchronously generates every applicable
     * responsive variant for the fixture, so browser tests can assert on
     * srcset/fetchpriority behavior instead of always exercising the
     * master-fallback path — and the AVIF copies, where a test turned them
     * on (withGdAvifEncoder()).
     */
    public static function writeWithVariants(int $width, int $height, MediaKind $kind = MediaKind::PostImage, bool $textured = false): MediaAsset
    {
        $asset = self::write($width, $height, $kind, $textured);

        app(MediaVariantGenerator::class)->generateAll($asset);

        return $asset->fresh();
    }

    /**
     * A Ready video post asset: tests/Fixtures/media/clip-with-sound.webm as
     * its master (VP8 and Opus, which the test browser plays — it has no
     * H.264), and a fixture picture's variants as its poster.
     */
    public static function writeVideo(bool $hasAudio = true): MediaAsset
    {
        $still = self::writeWithVariants(...self::LANDSCAPE_16X9);
        $filename = 'fixture-video-'.bin2hex(random_bytes(4)).'.mp4';
        copy(base_path('tests/Fixtures/media/clip-with-sound.webm'), self::directory().'/'.$filename);

        $video = MediaAsset::create([
            'kind' => MediaKind::PostImage,
            'media_type' => MediaType::Video,
            'duration_ms' => 2_000,
            'has_audio' => $hasAudio,
            'disk' => $still->disk,
            'path' => $filename,
            'original_filename' => $filename,
            'mime_type' => 'video/mp4',
            'extension' => 'mp4',
            'byte_size' => filesize(self::directory().'/'.$filename) ?: 0,
            'width' => 160,
            'height' => 90,
            'aspect_ratio' => round(160 / 90, 6),
            'orientation' => app(ImageOrientationClassifier::class)->classify(160, 90),
            'status' => MediaStatus::Ready,
            'visibility' => MediaVisibility::Public,
        ]);

        // The picture's variants become the video's poster.
        $still->variants()->update(['media_asset_id' => $video->id]);

        return $video->fresh();
    }

    /**
     * Removes every fixture written by write()/writeWithVariants() during
     * the test run, including nested variant subdirectories (variants are
     * always nested one level under the master's own filename — see
     * MediaVariantPathGenerator — so a flat glob would miss them).
     */
    public static function cleanup(): void
    {
        $directory = self::directory();

        if (! is_dir($directory)) {
            return;
        }

        self::removeDirectoryContents($directory);
    }

    private static function removeDirectoryContents(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.'/'.$entry;

            if (is_dir($path)) {
                self::removeDirectoryContents($path);
                rmdir($path);
            } else {
                unlink($path);
            }
        }
    }
}
