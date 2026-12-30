<?php

use App\Actions\Import\ResolveMediaLinkAction;
use App\Actions\Import\StoreImportedImageAction;
use App\Actions\Posts\CreatePostAction;
use App\Actions\Posts\FinalizePostMediaAction;
use App\Data\Posts\CreatePostData;
use App\Enums\MediaStatus;
use App\Enums\MediaTool;
use App\Enums\PostStatus;
use App\Exceptions\Import\ImportFetchException;
use App\Exceptions\Import\ImportSiteRefusingException;
use App\Exceptions\Import\MediaLinkRefusedException;
use App\Exceptions\Import\UnsafeImportUrlException;
use App\Exceptions\Import\YtDlpChallengeUnsolvedException;
use App\Jobs\ImportVideoAssetJob;
use App\Jobs\ProcessVideoAssetJob;
use App\Livewire\Feed\UploadPostForm;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Services\Media\Exceptions\MediaToolTimedOutException;
use App\Services\Media\Exceptions\MediaToolUnavailableException;
use App\Services\Media\MediaToolResult;
use App\Services\Media\MediaToolRunner;
use App\Support\Import\ImportHttpTransport;
use App\Support\Import\ImportTransportResponse;
use App\Support\Import\ResolvedImportTarget;
use App\Support\Import\SafeImportHttpClient;
use App\Support\Import\YtDlp;
use App\Support\Import\YtDlpIsolation;
use App\Support\Import\YtDlpProbeException;
use App\Support\Import\YtDlpSites;
use App\Support\Media\VideoUploadStorer;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * A video taken from a site's page with yt-dlp: only for the sites named in
 * import.ytdlp.sites, only through each one's extractor.
 */

beforeEach(function () {
    bindFakeHostResolver(['www.redgifs.com' => ['104.18.0.1'], 'media.redgifs.com' => ['104.18.0.3'], 'coub.com' => ['104.18.0.2'], 'www.instagram.com' => ['157.240.2.174']]);
    Http::preventStrayRequests();
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
});

it('gives yt-dlp only links to its sites, over https, and only their own extractor', function () {
    $sites = app(YtDlpSites::class);

    expect($sites->extractorFor('https://www.redgifs.com/watch/aloop'))->toBe('RedGifs')
        ->and($sites->extractorFor('https://www.instagram.com/reel/ABC123/'))->toBe('Instagram')
        // YouTube's videos and Shorts, on its subdomains too; a youtu.be link
        // only once the upload reads it as its watch page.
        ->and($sites->extractorFor('https://www.youtube.com/shorts/JcsN3h05J7k'))->toBe('Youtube')
        ->and($sites->extractorFor('https://m.youtube.com/watch?v=JcsN3h05J7k'))->toBe('Youtube')
        ->and($sites->extractorFor('https://youtu.be/JcsN3h05J7k'))->toBeNull()
        // Not on the list, whatever yt-dlp could do there.
        ->and($sites->extractorFor('https://coub.com/view/1'))->toBeNull()
        ->and($sites->extractorFor('https://www.youporn.com/watch/1/'))->toBeNull()
        ->and($sites->extractorFor('http://www.redgifs.com/watch/aloop'))->toBeNull()
        ->and($sites->extractorFor('https://evilredgifs.com/watch/aloop'))->toBeNull()
        ->and($sites->extractorFor('https://example.com/video'))->toBeNull();

    // The pinned Deno, named by its path, for YouTube's player challenge.
    $scratch = makeScratchDir('ytdlp-deno');
    config(['import.ytdlp.deno_binary' => writeExecutable($scratch.'/deno', "#!/bin/sh\n")]);

    try {
        $runner = ytDlpStandIn(ytDlpVideoJson());
        $probe = app(YtDlp::class)->probe('https://www.redgifs.com/watch/aloop');
    } finally {
        removeScratchDir($scratch);
    }

    expect($probe->durationSeconds)->toBe(13)
        ->and($probe->approximateBytes)->toBe(4_000_000)
        ->and($runner->calls[0]['arguments'])->toBe([
            '--ignore-config', '--no-plugin-dirs', '--no-cache-dir',
            '--use-extractors', 'RedGifs',
            '--no-playlist', '--socket-timeout', '15',
            '--js-runtimes', 'deno:'.$scratch.'/deno',
            '--dump-single-json', '--skip-download',
            '--', 'https://www.redgifs.com/watch/aloop',
        ]);

    // Another site's link never reaches yt-dlp at all.
    expect(app(YtDlp::class)->probe('https://example.com/video'))->toBeNull()
        ->and($runner->calls)->toHaveCount(1);
});

it('asks yt-dlp without a JavaScript runtime where the pinned Deno is not there', function () {
    config(['import.ytdlp.deno_binary' => sys_get_temp_dir().'/no-such-directory-'.bin2hex(random_bytes(4)).'/deno']);
    $runner = ytDlpStandIn(ytDlpVideoJson(['extractor_key' => 'Youtube']));

    expect(app(YtDlp::class)->probe('https://www.youtube.com/shorts/ym9CvWAe3cw'))->not->toBeNull()
        ->and($runner->calls[0]['arguments'])->not->toContain('--js-runtimes');
});

it('reports a JavaScript challenge yt-dlp could not solve, and goes on with what it found', function (string $warning, string $said) {
    Exceptions::fake();
    ytDlpStandIn(ytDlpVideoJson(['extractor_key' => 'Youtube']), probeWarning: "WARNING: ffmpeg not found. The downloaded format may not be the best available.\n{$warning}\n");

    expect(app(YtDlp::class)->probe('https://www.youtube.com/shorts/ym9CvWAe3cw'))->not->toBeNull();

    Exceptions::assertReported(fn (YtDlpChallengeUnsolvedException $exception): bool => $exception->getMessage() === "yt-dlp could not solve Youtube's JavaScript challenge: {$said}");
    Exceptions::assertReportedCount(1);
})->with([
    'no runtime found' => [
        'WARNING: [youtube] No supported JavaScript runtime could be found. Only deno is enabled by default.',
        'WARNING: [youtube] No supported JavaScript runtime could be found. Only deno is enabled by default.',
    ],
    'Deno failing at it' => [
        'WARNING: [youtube] [jsc:deno] Error running deno process (returncode: 1)',
        'WARNING: [youtube] [jsc:deno] Error running deno process (returncode: 1)',
    ],
    'a challenge left unsolved' => [
        'WARNING: [youtube] ym9CvWAe3cw: n challenge solving failed: Some formats may be missing.',
        'WARNING: [youtube] ym9CvWAe3cw: n challenge solving failed: Some formats may be missing.',
    ],
]);

it('reports nothing for a run that solved its challenge, or warned of something else', function () {
    Exceptions::fake();
    ytDlpStandIn(ytDlpVideoJson(['extractor_key' => 'Youtube']), probeWarning: "WARNING: ffmpeg not found. The downloaded format may not be the best available.\n");

    expect(app(YtDlp::class)->probe('https://www.youtube.com/shorts/ym9CvWAe3cw'))->not->toBeNull();

    Exceptions::assertNothingReported();
});

it('reports a challenge left unsolved by a download too, and keeps the file it took', function () {
    Exceptions::fake();
    ytDlpStandIn(null, downloadError: "WARNING: [youtube] ym9CvWAe3cw: n challenge solving failed: Some formats may be missing.\n");
    $directory = makeScratchDir('ytdlp-download');

    try {
        $file = app(YtDlp::class)->download('https://www.youtube.com/shorts/ym9CvWAe3cw', $directory);

        expect($file)->not->toBeNull();
    } finally {
        removeScratchDir($directory);
    }

    Exceptions::assertReported(YtDlpChallengeUnsolvedException::class);
});

it('finds no video on a page with none — a photo post — or when yt-dlp fails', function () {
    ytDlpStandIn(ytDlpVideoJson(['vcodec' => 'none', 'formats' => [['vcodec' => 'none']]]));
    expect(app(YtDlp::class)->probe('https://www.instagram.com/p/photo/'))->toBeNull();

    ytDlpStandIn(null);
    expect(app(YtDlp::class)->probe('https://www.redgifs.com/watch/aloop'))->toBeNull();
});

it('takes a video from a page on one of yt-dlp\'s sites as a draft that downloads it', function () {
    ytDlpStandIn(ytDlpVideoJson());

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'From RedGifs')
        ->set('importedImageUrl', 'https://www.redgifs.com/watch/aloop?ref=share')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitError', null);

    $post = Post::query()->sole();

    expect($post->source_url)->toBe('https://www.redgifs.com/watch/aloop')
        ->and(MediaAsset::query()->findOrFail($post->image_asset_id)->metadata['import']['url'])->toBe('https://www.redgifs.com/watch/aloop?ref=share');
    Queue::assertPushed(ImportVideoAssetJob::class);
});

it('says a page\'s video is too long before anything is downloaded', function () {
    ytDlpStandIn(ytDlpVideoJson(['duration' => 300]));

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'Too long')
        ->set('importedImageUrl', 'https://www.redgifs.com/watch/long')
        ->call('submit')
        ->assertSet('submitError', __('ui.upload.error_video_too_long', ['seconds' => 90]));

    expect(Post::query()->count())->toBe(0);
});

it('downloads a page\'s video through yt-dlp within the upload limits, then hands it on', function () {
    $runner = ytDlpStandIn();
    $post = app(CreatePostAction::class)->handle(User::factory()->create(), new CreatePostData(title: 'From RedGifs', videoUrl: 'https://www.redgifs.com/watch/aloop'));

    (new ImportVideoAssetJob((int) $post->image_asset_id))->handle(app(SafeImportHttpClient::class), app(VideoUploadStorer::class), app(FinalizePostMediaAction::class));

    $download = collect($runner->calls)->first(fn (array $call): bool => $call['tool'] === MediaTool::YtDlp)['arguments'];
    $asset = MediaAsset::query()->findOrFail($post->image_asset_id);

    expect($download)->toContain('--use-extractors', 'RedGifs', '--max-filesize', '100M', '--match-filters', 'duration<=?90', '--merge-output-format', 'mp4', '--no-playlist')
        ->and(array_slice($download, -2))->toBe(['--', 'https://www.redgifs.com/watch/aloop'])
        ->and($asset->metadata['import'])->toHaveKey('downloaded_at');
    Storage::disk('local')->assertExists($asset->path);
    Queue::assertPushed(ProcessVideoAssetJob::class);
    Http::assertNothingSent();
});

it('fails the post\'s media when yt-dlp takes nothing from the page', function () {
    ytDlpStandIn(downloads: false);
    $post = app(CreatePostAction::class)->handle(User::factory()->create(), new CreatePostData(title: 'Gone', videoUrl: 'https://www.redgifs.com/watch/gone'));

    (new ImportVideoAssetJob((int) $post->image_asset_id))->handle(app(SafeImportHttpClient::class), app(VideoUploadStorer::class), app(FinalizePostMediaAction::class));

    expect(MediaAsset::query()->findOrFail($post->image_asset_id)->status)->toBe(MediaStatus::Failed);
    Queue::assertNotPushed(ProcessVideoAssetJob::class);
});

it('holds the host to one probe per author and a few at once, while the author waits', function () {
    ytDlpStandIn(ytDlpVideoJson());
    $author = User::factory()->create();
    $held = Cache::store('database')->getStore()->lock('ytdlp-probe:user:'.$author->id, 30);
    $held->get();

    try {
        Livewire::actingAs($author)
            ->test(UploadPostForm::class)
            ->set('title', 'A second at once')
            ->set('importedImageUrl', 'https://www.redgifs.com/watch/aloop')
            ->call('submit')
            ->assertSet('submitError', __('ui.rate_limit.uploading'));
    } finally {
        $held->release();
    }

    expect(Post::query()->count())->toBe(0);
});

it('takes a page\'s video whose length the site does not say, holding it to the limit once downloaded, and leaves a video file\'s link to the plain download', function () {
    // As an Instagram reel read from its page: no length given.
    $runner = ytDlpStandIn(ytDlpVideoJson(['duration' => null]));

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'No length')
        ->set('importedImageUrl', 'https://www.redgifs.com/watch/unknown')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitError', null);

    $post = Post::query()->where('title', 'No length')->sole();
    app()->call([new ImportVideoAssetJob((int) $post->image_asset_id), 'handle']);
    $download = collect($runner->calls)->first(fn (array $call): bool => $call['tool'] === MediaTool::YtDlp && in_array('-o', $call['arguments'], true))['arguments'];

    // The download passes a length it does not know; processing holds the file to the limit.
    expect($download)->toContain('--match-filters', 'duration<=?'.config('uploads.videos.max_duration_seconds'));

    $runner->calls = [];

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A file on the site')
        ->set('importedImageUrl', 'https://media.redgifs.com/AFile.mp4')
        ->call('submit')
        ->assertHasNoErrors();

    expect($runner->calls)->toBe([])
        ->and(MediaAsset::query()->latest('id')->firstOrFail()->metadata['import']['url'])->toBe('https://media.redgifs.com/AFile.mp4');
});

it('takes a page\'s video whose codec yt-dlp was not told — null, or none at all — and refuses only an explicit none', function () {
    ytDlpStandIn(ytDlpVideoJson(['formats' => [['format_id' => 'html5', 'vcodec' => null, 'ext' => 'mp4']]]));
    expect(app(YtDlp::class)->probe('https://www.redgifs.com/watch/aloop'))->not->toBeNull();

    ytDlpStandIn(ytDlpVideoJson(['formats' => [['format_id' => 'img', 'vcodec' => 'none', 'acodec' => 'none']]]));
    expect(app(YtDlp::class)->probe('https://www.redgifs.com/watch/aloop'))->toBeNull();
});

it('refuses a page of a site yt-dlp knows but could not read, rather than posting its poster, and takes a photo post\'s photo', function () {
    ytDlpStandIn(null, probeError: 'ERROR: [RedGifs] aloop: Unable to extract video data; please report this issue');

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'Broken extractor')
        ->set('importedImageUrl', 'https://www.redgifs.com/watch/aloop')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.fetch_failed'));

    expect(Post::query()->count())->toBe(0);

    // A photo post: yt-dlp says there is no video in it, so its photo is taken instead.
    ytDlpStandIn(null);
    Http::fake(['www.instagram.com/*' => Http::response('<html><img class="EmbeddedMediaImage" src="https://www.instagram.com/photo.jpg" srcset="https://www.instagram.com/photo.jpg 1080w"></html>', 200, ['Content-Type' => 'text/html'])]);
    $this->mock(StoreImportedImageAction::class, function ($mock): void {
        $mock->shouldReceive('download')->once()->andReturn(UploadedFile::fake()->image('photo.jpg', 800, 600));
        $mock->shouldReceive('cleanup')->once();
    });

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'An Instagram photo')
        ->set('importedImageUrl', 'https://www.instagram.com/p/ABC123/')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitError', null);

    Queue::assertNotPushed(ImportVideoAssetJob::class);
});

it('runs yt-dlp as its target\'s own account through sudo where the host has it and its firewall is loaded, as the worker where it has none', function () {
    $worker = posix_getpwuid(posix_geteuid())['name'];
    $account = fn (array &$asked): Closure => function (string $name) use (&$asked): bool {
        $asked[] = $name;

        return true;
    };
    $asked = [];

    expect((new YtDlpIsolation($account($asked), armed: fn (): bool => true))->command('/usr/local/bin/yt-dlp'))
        ->toBe(['/usr/bin/sudo', '-n', '-u', "{$worker}-fetch", '--', '/usr/local/bin/yt-dlp'])
        // The worker's own name and the suffix: one account per target.
        ->and($asked)->toBe(["{$worker}-fetch"])
        ->and((new YtDlpIsolation(fn (): bool => false))->command('/usr/local/bin/yt-dlp'))->toBe(['/usr/local/bin/yt-dlp']);

    // The account there, its firewall not: never run as it without the table.
    expect(fn () => (new YtDlpIsolation(fn (): bool => true, armed: fn (): bool => false))->command('/usr/local/bin/yt-dlp'))
        ->toThrow(MediaToolUnavailableException::class);
});

it('opens the download directory to the account for the run, closes it after, and takes only a plain file it wrote as a copy of its own', function () {
    $worker = posix_getpwuid(posix_geteuid())['name'];
    $calls = [];
    $isolation = new YtDlpIsolation(fn (): bool => true, function (array $arguments) use (&$calls): bool {
        $calls[] = $arguments;

        return true;
    }, fn (): bool => true);
    $directory = makeScratchDir('ytdlp-run').'/download-abc.d';
    mkdir($directory, 0o700);

    try {
        $isolation->share($directory);
        file_put_contents($directory.'/download.mp4', 'the video');
        $taken = $isolation->take($directory, $directory.'/download.mp4');

        expect($calls)->toBe([
            ['-m', "u:{$worker}-fetch:x", dirname($directory)],
            ['-m', "u:{$worker}-fetch:rwx,d:u:{$worker}-fetch:rwx,d:u:{$worker}:rwx", $directory],
            ['-x', "u:{$worker}-fetch,d:u:{$worker}-fetch", $directory],
        ])
            ->and($taken)->toBe($directory.'/taken.mp4')
            ->and(file_get_contents($taken))->toBe('the video');

        // A link, or a file with a second name, is never taken.
        symlink('/etc/hosts', $directory.'/linked.mp4');
        link($directory.'/download.mp4', $directory.'/hard.mp4');
        expect($isolation->take($directory, $directory.'/linked.mp4'))->toBeNull()
            ->and($isolation->take($directory, $directory.'/download.mp4'))->toBeNull();
    } finally {
        removeScratchDir(dirname($directory));
    }

    $refusing = new YtDlpIsolation(fn (): bool => true, fn (): bool => false, fn (): bool => true);
    $there = makeScratchDir('ytdlp-refused');
    expect(fn () => $refusing->share('/tmp/x/download.d'))->toThrow(RuntimeException::class)
        ->and(fn () => $refusing->take($there, null))->toThrow(RuntimeException::class);
    removeScratchDir($there);

    // Without the account, nothing is opened or closed, and the file is taken as it is.
    $calls = [];
    $none = new YtDlpIsolation(fn (): bool => false, function (array $arguments) use (&$calls): bool {
        $calls[] = $arguments;

        return true;
    });
    $none->share('/tmp/x/download.d');
    expect($none->take('/tmp/x/download.d', '/tmp/x/download.d/download.mp4'))->toBe('/tmp/x/download.d/download.mp4')
        ->and($calls)->toBe([]);
});

it('tells sudo refusing yt-dlp from yt-dlp failing on a page, and from a warning sudo prints before it runs', function () {
    expect(YtDlpIsolation::refused(1, "sudo: a password is required\n"))->toBeTrue()
        ->and(YtDlpIsolation::refused(1, "sudo: user rateguru-staging is not allowed to execute '/bin/true' as rateguru-staging-fetch\n"))->toBeTrue()
        ->and(YtDlpIsolation::refused(1, 'ERROR: [RedGifs] aloop: Unable to extract'))->toBeFalse()
        // A warning, and yt-dlp ran: no refusal.
        ->and(YtDlpIsolation::refused(0, "sudo: unable to resolve host web-1: Name or service not known\n"))->toBeFalse()
        ->and(YtDlpIsolation::refused(1, "sudo: unable to resolve host web-1\nERROR: [RedGifs] Unable to extract\n"))->toBeFalse();
});

it('never runs yt-dlp as the worker on a host prepared for isolation that has no account for it', function () {
    expect(fn () => (new YtDlpIsolation(fn (): bool => false, armed: fn (): bool => true))->command('/usr/local/bin/yt-dlp'))
        ->toThrow(MediaToolUnavailableException::class)
        // Nor opens anything to an account that may not run.
        ->and(fn () => (new YtDlpIsolation(fn (): bool => true, fn (): bool => true, fn (): bool => false))->share('/tmp/x/download.d'))
        ->toThrow(MediaToolUnavailableException::class);
});

it('closes the directory to the account when the run ends in an exception, and never copies a file larger than an upload may be', function () {
    $calls = [];
    $isolation = new YtDlpIsolation(fn (): bool => true, function (array $arguments) use (&$calls): bool {
        $calls[] = $arguments[0];

        return true;
    }, fn (): bool => true);
    app()->instance(YtDlpIsolation::class, $isolation);
    app()->instance(MediaToolRunner::class, new class implements MediaToolRunner
    {
        public function run(MediaTool $tool, array $arguments, int $timeoutSeconds): MediaToolResult
        {
            throw MediaToolTimedOutException::after($tool, $timeoutSeconds);
        }
    });
    $directory = makeScratchDir('ytdlp-run').'/download-abc.d';
    mkdir($directory, 0o700);

    try {
        expect(fn () => app(YtDlp::class)->download('https://www.redgifs.com/watch/aloop', $directory))->toThrow(MediaToolTimedOutException::class)
            ->and($calls)->toBe(['-m', '-m', '-x']);

        config(['uploads.videos.max_kilobytes' => 1]);
        file_put_contents($directory.'/download.mp4', str_repeat('x', 2048));
        expect($isolation->take($directory, $directory.'/download.mp4'))->toBeNull();
    } finally {
        removeScratchDir(dirname($directory));
    }
});

it('refuses a link to try later when yt-dlp cannot answer, never taking an Instagram reel for a photo post', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A reel')
        ->set('importedImageUrl', 'https://www.instagram.com/reel/ABC123/');

    app()->instance(MediaToolRunner::class, new class implements MediaToolRunner
    {
        public function run(MediaTool $tool, array $arguments, int $timeoutSeconds): MediaToolResult
        {
            throw MediaToolUnavailableException::cannotStart($tool);
        }
    });
    Exceptions::fake();

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A reel')
        ->set('importedImageUrl', 'https://www.instagram.com/reel/ABC123/')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.fetch_failed'));

    expect(Post::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses a page yt-dlp failed to read, never taking it for a photo post, and goes on with one it says has no video', function () {
    ytDlpStandIn(null, probeError: 'ERROR: [Instagram] ABC123: Unable to extract shared data; please report this issue');
    expect(fn () => app(YtDlp::class)->probe('https://www.instagram.com/reel/ABC123/'))->toThrow(YtDlpProbeException::class);

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A reel')
        ->set('importedImageUrl', 'https://www.instagram.com/reel/ABC123/')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.fetch_failed'));
    expect(Post::query()->count())->toBe(0);
    Http::assertNothingSent();

    ytDlpStandIn(null);
    expect(app(YtDlp::class)->probe('https://www.instagram.com/p/ABC123/'))->toBeNull();
});

it('refuses an Instagram carousel with a video among its photos, and takes one of photos alone as a photo post', function () {
    $carousel = fn (array $entries): string => (string) json_encode(['_type' => 'playlist', 'extractor_key' => 'Instagram', 'entries' => $entries]);
    ytDlpStandIn($carousel([['_type' => 'url', 'formats' => [['vcodec' => 'none', 'url' => 'https://x/1.jpg']]], json_decode(ytDlpVideoJson(), true)]));

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A carousel')
        ->set('importedImageUrl', 'https://www.instagram.com/p/CAROUSEL/')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.unsupported'));

    ytDlpStandIn($carousel([['formats' => [['vcodec' => 'none', 'url' => 'https://x/1.jpg']]], ['formats' => [['vcodec' => 'none', 'url' => 'https://x/2.jpg']]]]));
    expect(app(YtDlp::class)->probe('https://www.instagram.com/p/CAROUSEL/'))->toBeNull();
});

it('sends a download yt-dlp failed at back to the job to try once more, and gives up on a page with no video at once', function () {
    $post = app(CreatePostAction::class)->handle(User::factory()->create(), new CreatePostData(title: 'From RedGifs', videoUrl: 'https://www.redgifs.com/watch/aloop'));
    ytDlpStandIn(downloadExit: 1, downloadError: 'ERROR: [RedGifs] aloop: HTTP Error 503: Service Unavailable');

    expect(fn () => app()->call([new ImportVideoAssetJob((int) $post->image_asset_id), 'handle']))->toThrow(ImportFetchException::class);
    expect(MediaAsset::query()->findOrFail($post->image_asset_id)->status)->toBe(MediaStatus::Processing);

    ytDlpStandIn(downloadExit: 1, downloadError: 'ERROR: [RedGifs] aloop: There is no video in this post');
    app()->call([new ImportVideoAssetJob((int) $post->image_asset_id), 'handle']);
    expect(MediaAsset::query()->findOrFail($post->image_asset_id)->status)->toBe(MediaStatus::Failed);
});

it('takes a silent video too: its video alone, after every choice with sound', function () {
    $post = app(CreatePostAction::class)->handle(User::factory()->create(), new CreatePostData(title: 'Silent', videoUrl: 'https://www.redgifs.com/watch/silent'));
    $runner = ytDlpStandIn();

    app()->call([new ImportVideoAssetJob((int) $post->image_asset_id), 'handle']);

    $download = collect($runner->calls)->first(fn (array $call): bool => $call['tool'] === MediaTool::YtDlp && in_array('-f', $call['arguments'], true))['arguments'];
    expect($download[array_search('-f', $download, true) + 1])->toEndWith('/bv*[height<=1080]/b');
});

it('never writes its copy through an entry the account left at that name', function () {
    $isolation = new YtDlpIsolation(fn (): bool => true, fn (): bool => true, fn (): bool => true);
    $directory = makeScratchDir('ytdlp-take').'/download-abc.d';
    mkdir($directory, 0o700);
    $victim = dirname($directory).'/victim.txt';
    file_put_contents($victim, 'the worker\'s own file');

    try {
        file_put_contents($directory.'/download.mp4', 'the video');
        symlink($victim, $directory.'/taken.mp4');
        Exceptions::fake();

        expect($isolation->take($directory, $directory.'/download.mp4'))->toBeNull()
            ->and(file_get_contents($victim))->toBe('the worker\'s own file');
    } finally {
        removeScratchDir(dirname($directory));
    }
});

it('takes an answer that names no media for no answer at all, never for a page without a video', function (string $answer) {
    ytDlpStandIn($answer);

    expect(fn () => app(YtDlp::class)->probe('https://www.instagram.com/reel/ABC123/'))->toThrow(YtDlpProbeException::class);
})->with([
    'an empty object' => ['{}'],
    'a carousel listing nothing' => ['{"_type":"playlist","extractor_key":"Instagram"}'],
    'a carousel of no entries' => ['{"_type":"playlist","entries":[]}'],
    'an answer of another kind' => ['{"_type":"url","url":"https://www.instagram.com/p/X/"}'],
    'a video answer with no formats in its list' => ['{"_type":"video","formats":[]}'],
    'a carousel with an empty entry' => ['{"_type":"playlist","entries":[{}]}'],
    'a carousel with one photo and an empty entry' => ['{"_type":"playlist","entries":[{"formats":[{"vcodec":"none","url":"https://x/1.jpg"}]},{}]}'],
    'a carousel with an entry that is no object' => ['{"_type":"playlist","entries":["x"]}'],
]);

it('logs why a page could not be read: yt-dlp\'s last error line, or what was wrong with its answer', function () {
    Log::spy();
    ytDlpStandIn(null, probeError: "WARNING: something\nERROR: [Instagram] ABC123: Unable to extract shared data; please report this issue\n");

    expect(fn () => app(YtDlp::class)->probe('https://www.instagram.com/reel/ABC123/'))->toThrow(YtDlpProbeException::class);

    Log::shouldHaveReceived('warning')->with('YtDlp: a page could not be read.', ['extractor' => 'Instagram', 'why' => 'ERROR: [Instagram] ABC123: Unable to extract shared data; please report this issue']);
});

it('reads a Facebook share link that leads to a post as the reel of the post\'s id, which a server needs no account for', function () {
    config(['import.ytdlp.sites' => ['facebook.com' => 'Facebook']]);
    bindFakeHostResolver(['www.facebook.com' => ['157.240.2.35']]);
    // Where the share link leads, asked once and not followed: the post, which sends a server to log in.
    $transport = new ScriptedImportHttpTransport([new ImportTransportResponse(302, ['location' => 'https://www.facebook.com/story.php?story_fbid=1085683734522640&id=100043959461337&rdid=Vv'], '')]);
    app()->instance(ImportHttpTransport::class, $transport);
    $runner = ytDlpStandIn(ytDlpVideoJson(['extractor_key' => 'FacebookReel', 'duration' => 300]));

    // The reel's own answer: too long, said as for any video.
    expect(fn () => app(ResolveMediaLinkAction::class)->handle(User::factory()->create(), 'https://www.facebook.com/share/r/1cNu51Ui5A/?mibextid=wwXIfr'))
        ->toThrow(MediaLinkRefusedException::class, __('ui.upload.error_video_too_long', ['seconds' => 90]));

    expect(collect($transport->calls)->map(fn ($target) => $target->url)->all())->toBe(['https://www.facebook.com/share/r/1cNu51Ui5A/?mibextid=wwXIfr'])
        ->and(end($runner->calls[0]['arguments']))->toBe('https://www.facebook.com/reel/1085683734522640');
});

it('keeps a Facebook share link that leads to a watch page as that page, its video\'s v and nothing else of its query', function () {
    config(['import.ytdlp.sites' => ['facebook.com' => 'Facebook']]);
    bindFakeHostResolver(['www.facebook.com' => ['157.240.2.35']]);
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([new ImportTransportResponse(302, ['location' => 'https://www.facebook.com/watch/?v=1085683734522640&rdid=Vv&fbclid=x'], '')]));
    $runner = ytDlpStandIn(ytDlpVideoJson(['extractor_key' => 'Facebook']));

    $resolved = app(ResolveMediaLinkAction::class)->handle(User::factory()->create(), 'https://www.facebook.com/share/v/1L1NvkkCyQ/?mibextid=wwXIfr');

    expect(end($runner->calls[0]['arguments']))->toBe('https://www.facebook.com/watch/?v=1085683734522640')
        ->and($resolved->videoUrl)->toBe('https://www.facebook.com/watch/?v=1085683734522640')
        ->and($resolved->source)->toBe('https://www.facebook.com/watch/?v=1085683734522640');
});

it('reads a Facebook share link as it is when it leads nowhere the rule knows, and logs where', function (Closure $answer) {
    config(['import.ytdlp.sites' => ['facebook.com' => 'Facebook']]);
    bindFakeHostResolver(['www.facebook.com' => ['157.240.2.35']]);
    app()->instance(ImportHttpTransport::class, $transport = new ScriptedImportHttpTransport([$answer]));
    $runner = ytDlpStandIn(ytDlpVideoJson(['extractor_key' => 'Facebook']));
    Log::spy();

    app(ResolveMediaLinkAction::class)->handle(User::factory()->create(), 'https://www.facebook.com/share/v/1L1NvkkCyQ/');

    expect(end($runner->calls[0]['arguments']))->toBe('https://www.facebook.com/share/v/1L1NvkkCyQ/')
        ->and($transport->calls)->toHaveCount(1);
    // Asked, and answered: an answer that leads nowhere it knows is logged, which no failure to ask is.
    Log::shouldHaveReceived('warning')->with('ResolveMediaLinkAction: a Facebook share link led nowhere it knows.', Mockery::any())->once();
})->with([
    'an error' => [fn () => new ImportTransportResponse(400, [], '')],
    'a photo' => [fn () => new ImportTransportResponse(302, ['location' => 'https://www.facebook.com/photo/?fbid=1'], '')],
]);

it('reads a Facebook share link as it is when where it leads cannot be asked, and refuses one it may not ask at all', function () {
    config(['import.ytdlp.sites' => ['facebook.com' => 'Facebook']]);
    bindFakeHostResolver(['www.facebook.com' => ['157.240.2.35']]);
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        fn (ResolvedImportTarget $target) => throw ImportFetchException::connectionError($target->url, 'reset'),
    ]));
    $runner = ytDlpStandIn(ytDlpVideoJson(['extractor_key' => 'Facebook']));
    Log::spy();

    app(ResolveMediaLinkAction::class)->handle(User::factory()->create(), 'https://www.facebook.com/share/v/1L1NvkkCyQ/');

    expect(end($runner->calls[0]['arguments']))->toBe('https://www.facebook.com/share/v/1L1NvkkCyQ/');
    Log::shouldNotHaveReceived('warning', ['ResolveMediaLinkAction: a Facebook share link led nowhere it knows.', Mockery::any()]);

    // A share link whose name leads to a private address is asked nothing, and refused as any such link is.
    bindFakeHostResolver(['www.facebook.com' => ['10.0.0.5']]);
    app()->instance(ImportHttpTransport::class, $transport = new ScriptedImportHttpTransport([]));

    expect(fn () => app(ResolveMediaLinkAction::class)->handle(User::factory()->create(), 'https://www.facebook.com/share/v/1L1NvkkCyQ/'))
        ->toThrow(UnsafeImportUrlException::class)
        ->and($transport->calls)->toBeEmpty();
});

it('takes a page\'s still from its list of stills when the extractor names no single one, as RedGifs\' does', function () {
    ytDlpStandIn(ytDlpVideoJson(['thumbnails' => [
        ['id' => 'poster', 'url' => 'https://media.redgifs.com/ALoop-poster.jpg'],
        ['id' => 'insecure', 'url' => 'http://media.redgifs.com/ALoop-plain.jpg'],
        ['id' => 'thumbnail', 'url' => 'https://media.redgifs.com/ALoop-mobile.jpg'],
    ]]));

    expect(app(YtDlp::class)->probe('https://www.redgifs.com/watch/aloop')->thumbnail)->toBe('https://media.redgifs.com/ALoop-mobile.jpg');

    // Its own still, where it names one, comes first; none over plain http.
    ytDlpStandIn(ytDlpVideoJson(['thumbnail' => 'https://media.redgifs.com/ALoop-own.jpg', 'thumbnails' => [['url' => 'https://media.redgifs.com/ALoop-mobile.jpg']]]));
    expect(app(YtDlp::class)->probe('https://www.redgifs.com/watch/aloop')->thumbnail)->toBe('https://media.redgifs.com/ALoop-own.jpg');

    ytDlpStandIn(ytDlpVideoJson(['thumbnails' => [['url' => 'http://media.redgifs.com/ALoop-plain.jpg']]]));
    expect(app(YtDlp::class)->probe('https://www.redgifs.com/watch/aloop')->thumbnail)->toBeNull();
});

it('shows a pasted page\'s video before posting — its still and length — and posts it without reading the link again', function () {
    $runner = ytDlpStandIn(ytDlpVideoJson(['thumbnail' => 'https://media.redgifs.com/a-poster.jpg']));
    $probes = fn (): int => collect($runner->calls)->filter(fn (array $call): bool => in_array('--dump-single-json', $call['arguments'], true))->count();

    $form = Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', ' https://www.redgifs.com/watch/aloop ')
        ->assertHasNoErrors()
        ->assertSet('linkPreview', ['video' => true, 'image' => 'https://media.redgifs.com/a-poster.jpg', 'play' => null, 'duration' => '0:13'])
        ->assertSeeText(__('ui.upload.link_preview_video').' · 0:13')
        ->assertSeeHtml('src="https://media.redgifs.com/a-poster.jpg"');
    expect($probes())->toBe(1);

    // Read once: the same link again shows the same, and posting it reads nothing more.
    $form->call('previewLink', 'https://www.redgifs.com/watch/aloop')
        ->set('title', 'Previewed')
        ->set('importedImageUrl', 'https://www.redgifs.com/watch/aloop')
        ->call('submit')
        ->assertSet('submitError', null);

    expect($probes())->toBe(1)
        ->and(Post::query()->where('title', 'Previewed')->sole()->imageAsset->metadata['import']['url'])->toBe('https://www.redgifs.com/watch/aloop');
});

it('says at once, by the link, why a pasted link cannot be posted, and shows a picture\'s link as the picture', function () {
    // Where Livewire keeps its temporary uploads under test: the fetched picture's copy goes there.
    Storage::fake('tmp-for-tests');
    ytDlpStandIn(ytDlpVideoJson(['duration' => 9999]));
    bindFakeHostResolver(['www.redgifs.com' => ['104.18.0.1'], 'cdn.example.com' => ['93.184.216.34']]);
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480)),
    ]));

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://www.redgifs.com/watch/long')
        ->assertHasErrors(['importedImageUrl' => __('ui.upload.error_video_too_long', ['seconds' => (int) config('uploads.videos.max_duration_seconds')])])
        ->assertSet('linkPreview', null)
        // A picture's own link is fetched, and shown as the copy that would be posted.
        ->call('previewLink', 'https://cdn.example.com/photo.jpg')
        ->assertHasNoErrors()
        ->assertSet('linkPreview', fn (array $preview): bool => $preview['video'] === false && $preview['play'] === null && $preview['duration'] === null && str_contains((string) $preview['image'], 'preview-file'))
        // Emptied: nothing shown.
        ->call('previewLink', '')
        ->assertSet('linkPreview', null)
        ->assertSet('previewedLink', '');
});

it('reads nothing for a guest, nor for an account that may not post', function () {
    $runner = ytDlpStandIn(ytDlpVideoJson());

    Livewire::actingAs(User::factory()->unverified()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://www.redgifs.com/watch/aloop')
        ->assertSet('linkPreview', null);

    expect($runner->calls)->toBe([]);
});

it('keeps a YouTube watch link\'s video in the post\'s source, and nothing else of its query', function () {
    bindFakeHostResolver(['www.youtube.com' => ['142.250.0.1']]);
    ytDlpStandIn(ytDlpVideoJson(['extractor_key' => 'Youtube']));

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'From YouTube')
        ->set('importedImageUrl', 'https://www.youtube.com/watch?v=jNQXAC9IVRw&t=10s&si=tracking')
        ->call('submit')
        ->assertSet('submitError', null);

    expect(Post::query()->where('title', 'From YouTube')->sole()->source_url)->toBe('https://www.youtube.com/watch?v=jNQXAC9IVRw');
});

it('takes a youtu.be link, as YouTube\'s Share button gives it, as the watch page of its video', function (string $link) {
    bindFakeHostResolver(['www.youtube.com' => ['142.250.0.1']]);
    $runner = ytDlpStandIn(ytDlpVideoJson(['extractor_key' => 'Youtube']));

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'Shared from YouTube')
        ->set('importedImageUrl', $link)
        ->call('submit')
        ->assertSet('submitError', null);

    expect(Post::query()->where('title', 'Shared from YouTube')->sole()->source_url)->toBe('https://www.youtube.com/watch?v=jNQXAC9IVRw')
        ->and(collect($runner->calls)->flatten()->filter(fn (mixed $part): bool => is_string($part) && str_contains($part, 'youtu'))->unique()->values()->all())
        ->toContain('https://www.youtube.com/watch?v=jNQXAC9IVRw');
})->with([
    'as shared' => ['https://youtu.be/jNQXAC9IVRw?si=AbCdEf123'],
    'with a start time' => ['https://youtu.be/jNQXAC9IVRw?t=42'],
    'bare' => ['https://youtu.be/jNQXAC9IVRw'],
]);

it('lets the preview go when the upload form opens again, and posts nothing it read once imports are switched off', function () {
    ytDlpStandIn(ytDlpVideoJson());

    $form = Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://www.redgifs.com/watch/aloop')
        ->assertSet('previewedLink', 'https://www.redgifs.com/watch/aloop')
        ->call('resetUploadForm')
        ->assertSet('linkPreview', null)
        ->assertSet('previewedLink', '')
        ->assertSet('previewedResolution', null)
        ->call('previewLink', 'https://www.redgifs.com/watch/aloop');

    ProjectSettings::factory()->create(['feature_flags' => ['allow_url_imports' => false]]);
    app(ProjectSettingsManager::class)->flush();

    $form->set('title', 'Too late')
        ->set('importedImageUrl', 'https://www.redgifs.com/watch/aloop')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.feature_disabled'));

    expect(Post::query()->where('title', 'Too late')->exists())->toBeFalse();
});

it('takes what a preview read once, and keeps it through a submit the form refuses before any link is read', function () {
    $runner = ytDlpStandIn(ytDlpVideoJson());
    $probes = fn (): int => collect($runner->calls)->filter(fn (array $call): bool => in_array('--dump-single-json', $call['arguments'], true))->count();

    $form = Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://www.redgifs.com/watch/aloop')
        ->set('importedImageUrl', 'https://www.redgifs.com/watch/aloop')
        // No title: refused before the link is touched, so the preview's reading stays.
        ->call('submit')
        ->assertHasErrors('title')
        ->assertSet('previewedLink', 'https://www.redgifs.com/watch/aloop');
    expect($probes())->toBe(1);

    $form->set('title', 'Second try')->call('submit')->assertSet('submitError', null);

    expect($probes())->toBe(1)
        ->and(Post::query()->where('title', 'Second try')->exists())->toBeTrue();
});

it('gives yt-dlp any other page, with every extractor but the generic one, only where it runs isolated — never a file, a post on X or a blocked host', function () {
    $isolated = fn (bool $armed) => app()->instance(YtDlpIsolation::class, new YtDlpIsolation(fn (): bool => true, fn (): bool => true, fn (): bool => $armed));
    $sites = fn (): YtDlpSites => app(YtDlpSites::class);
    config(['import.ytdlp.blocked_domains' => ['blocked.example']]);

    $isolated(true);
    expect($sites()->extractorFor('https://vimeo.com/123456'))->toBe(YtDlpSites::ANY)
        ->and(YtDlpSites::ANY)->toBe('default,-generic')
        ->and($sites()->extractorFor('https://www.facebook.com/watch/?v=1'))->toBe(YtDlpSites::ANY)
        // A named site keeps its own extractor.
        ->and($sites()->extractorFor('https://www.youtube.com/shorts/JcsN3h05J7k'))->toBe('Youtube')
        // X's own reader takes its video; files go to the plain download.
        ->and($sites()->extractorFor('https://x.com/someone/status/1'))->toBeNull()
        ->and($sites()->extractorFor('https://cdn.example.com/clip.mp4'))->toBeNull()
        ->and($sites()->extractorFor('https://cdn.example.com/photo.jpg'))->toBeNull()
        ->and($sites()->extractorFor('https://www.blocked.example/video/1'))->toBeNull()
        ->and($sites()->extractorFor('http://vimeo.com/123456'))->toBeNull();

    // Not isolated — the firewall not loaded, or no account: the named sites only.
    $isolated(false);
    expect($sites()->extractorFor('https://vimeo.com/123456'))->toBeNull()
        ->and($sites()->extractorFor('https://www.youtube.com/shorts/JcsN3h05J7k'))->toBe('Youtube');

    $isolated(true);
    config(['import.ytdlp.any_site' => false]);
    expect($sites()->extractorFor('https://vimeo.com/123456'))->toBeNull();
});

it('posts any other page\'s video yt-dlp finds', function () {
    app()->instance(YtDlpIsolation::class, new YtDlpIsolation(fn (): bool => true, fn (): bool => true, fn (): bool => true));
    bindFakeHostResolver(['vimeo.com' => ['151.101.0.217']]);

    $runner = ytDlpStandIn(ytDlpVideoJson(['extractor_key' => 'Vimeo']));
    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'From Vimeo')
        ->set('importedImageUrl', 'https://vimeo.com/123456')
        ->call('submit')
        ->assertSet('submitError', null);

    expect(Post::query()->where('title', 'From Vimeo')->sole()->status)->toBe(PostStatus::Draft)
        ->and($runner->calls[0]['arguments'])->toContain('--use-extractors', 'default,-generic');

});

it('asks yt-dlp of a page given over plain http at its https address alone', function (string $link, string $asked, bool $isolated) {
    app()->instance(YtDlpIsolation::class, new YtDlpIsolation(fn (): bool => true, fn (): bool => true, fn (): bool => $isolated));
    bindFakeHostResolver(['www.redgifs.com' => ['104.18.0.1'], 'vimeo.com' => ['151.101.0.217']]);
    $runner = ytDlpStandIn(ytDlpVideoJson());

    $resolved = app(ResolveMediaLinkAction::class)->handle(User::factory()->create(), $link);

    expect([$resolved->videoUrl, $resolved->source])->toBe([$asked, $asked])
        ->and($runner->calls)->toHaveCount(1)
        ->and(array_slice($runner->calls[0]['arguments'], -2))->toBe(['--', $asked]);
})->with([
    'a named site\'s' => ['http://www.redgifs.com/watch/aloop', 'https://www.redgifs.com/watch/aloop', false],
    'with its usual port written out' => ['HTTP://www.redgifs.com:80/watch/aloop', 'https://www.redgifs.com/watch/aloop', false],
    'with https\'s port' => ['http://www.redgifs.com:443/watch/aloop', 'https://www.redgifs.com/watch/aloop', false],
    'with a port written with zeros' => ['http://www.redgifs.com:080/watch/aloop', 'https://www.redgifs.com/watch/aloop', false],
    'with https\'s port written with zeros' => ['http://www.redgifs.com:00443/watch/aloop', 'https://www.redgifs.com/watch/aloop', false],
    'any other site\'s' => ['http://vimeo.com/123456', 'https://vimeo.com/123456', true],
]);

it('takes the picture of a page over plain http that yt-dlp knows nothing of from the page as it was given', function () {
    app()->instance(YtDlpIsolation::class, new YtDlpIsolation(fn (): bool => true, fn (): bool => true, fn (): bool => true));
    bindFakeHostResolver(['news.example.org' => ['93.184.216.40']]);
    ytDlpStandIn(null, probeError: 'ERROR: No suitable extractor found for URL https://news.example.org/story');
    Http::fake(['http://news.example.org/story' => Http::response('<head><meta property="og:image" content="http://news.example.org/story.jpg"></head>', 200, ['Content-Type' => 'text/html'])]);

    expect(app(ResolveMediaLinkAction::class)->handle(User::factory()->create(), 'http://news.example.org/story')->imageUrl)->toBe('http://news.example.org/story.jpg');
});

// A page no extractor knows is not refused, not logged — its picture is
// taken — whichever way yt-dlp says so: without the generic extractor, that
// none matched; from one that matched, that it does not support the page.
it('takes the picture of a page no yt-dlp extractor knows, as any link', function (string $diagnostic) {
    app()->instance(YtDlpIsolation::class, new YtDlpIsolation(fn (): bool => true, fn (): bool => true, fn (): bool => true));
    bindFakeHostResolver(['news.example.org' => ['93.184.216.40'], 'cdn.example.org' => ['93.184.216.41']]);
    Log::spy();
    ytDlpStandIn(null, probeError: $diagnostic);
    Http::fake([
        'news.example.org/*' => Http::response('<head><meta property="og:image" content="https://cdn.example.org/story.jpg"></head>', 200, ['Content-Type' => 'text/html']),
    ]);
    $this->mock(StoreImportedImageAction::class, function ($mock): void {
        $mock->shouldReceive('download')->once()->with('https://cdn.example.org/story.jpg')->andReturn(UploadedFile::fake()->image('story.jpg', 800, 600));
        $mock->shouldReceive('cleanup')->once();
    });

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A story')
        ->set('importedImageUrl', 'https://news.example.org/story')
        ->call('submit')
        ->assertSet('submitError', null);

    expect(Post::query()->where('title', 'A story')->exists())->toBeTrue();
    Log::shouldNotHaveReceived('warning');
})->with([
    'no extractor matched' => 'ERROR: No suitable extractor found for URL https://news.example.org/story',
    'the generic extractor\'s answer' => 'ERROR: Unsupported URL: https://news.example.org/story',
]);

it('says a page that did not show its own picture cannot be imported, rather than posting the site\'s logo', function () {
    bindFakeHostResolver(['nsfw.example' => ['93.184.216.50']]);
    Http::fake([
        'nsfw.example/*' => Http::response('<head><meta property="og:url" content="https://nsfw.example/"><meta property="og:image" content="https://nsfw.example/assets/og-image.png"></head>', 200, ['Content-Type' => 'text/html']),
    ]);
    $this->mock(StoreImportedImageAction::class, fn ($mock) => $mock->shouldNotReceive('download'));

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A logo')
        ->set('importedImageUrl', 'https://nsfw.example/post/aRLwNBB')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.unsupported'));

    expect(Post::query()->count())->toBe(0);
});

it('tells the author a site refusing this server is to be uploaded from instead, and reports it as the site refusing, nothing else', function (string $diagnostic) {
    Exceptions::fake();
    Log::spy();
    ytDlpStandIn(null, probeError: $diagnostic);

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'Refused')
        ->set('importedImageUrl', 'https://www.redgifs.com/watch/aloop')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.site_refusing'));

    expect(Post::query()->count())->toBe(0);
    Log::shouldHaveReceived('warning')->with('Import: a site refused a link.', Mockery::on(fn (array $context): bool => $context['site'] === 'redgifs.com'));
    Exceptions::assertReported(fn (ImportSiteRefusingException $exception): bool => str_starts_with($exception->getMessage(), 'redgifs.com refused https://www.redgifs.com/watch/aloop ('));
    Exceptions::assertReportedCount(1);
})->with([
    'too many requests' => 'ERROR: [RedGifs] aloop: Unable to download JSON metadata: HTTP Error 429: Too Many Requests',
    'forbidden' => 'ERROR: [RedGifs] aloop: Unable to download JSON metadata: HTTP Error 403: Forbidden',
    'a check that it is no robot' => 'ERROR: [youtube] abc: Sign in to confirm you’re not a bot. Use --cookies-from-browser or --cookies for the authentication.',
    'a rate limit' => 'ERROR: [Instagram] ABC: Requested content is not available, rate-limit reached or login required.',
]);

it('refuses a page\'s video when yt-dlp takes it from a blocked site, before anything of it is downloaded', function () {
    blockImportsFrom('youtube.com');
    // An allowed page that only carries a YouTube video: yt-dlp answers with YouTube's page.
    ytDlpStandIn(ytDlpVideoJson(['webpage_url' => 'https://www.youtube.com/watch?v=jNQXAC9IVRw']));
    Exceptions::fake();

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://www.redgifs.com/watch/aloop')
        ->assertSee(__('import.errors.domain_blocked'))
        ->set('title', 'Embedded')
        ->set('importedImageUrl', 'https://www.redgifs.com/watch/aloop')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.domain_blocked'));

    expect(Post::query()->count())->toBe(0);
    Queue::assertNotPushed(ImportVideoAssetJob::class);
    Exceptions::assertNothingReported();
});

it('refuses a previewed page\'s video when its site was blocked before it was posted', function (string $link, string $site, array $answer) {
    bindFakeHostResolver(['www.redgifs.com' => ['104.18.0.1'], 'www.youtube.com' => ['142.250.0.1']]);
    ytDlpStandIn(ytDlpVideoJson($answer));

    $form = Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', $link)
        ->assertHasNoErrors();

    blockImportsFrom($site);

    $form->set('title', 'Previewed')
        ->set('importedImageUrl', $link)
        ->call('submit')
        ->assertSet('submitError', __('import.errors.domain_blocked'));

    expect(Post::query()->count())->toBe(0);
})->with([
    'its own site' => ['https://www.redgifs.com/watch/aloop', 'redgifs.com', []],
    'a youtu.be link, once YouTube is blocked' => ['https://youtu.be/jNQXAC9IVRw', 'youtube.com', []],
    'a youtu.be link, once youtu.be alone is blocked' => ['https://youtu.be/jNQXAC9IVRw', 'youtu.be', []],
    // An allowed page that only carries a YouTube video: yt-dlp answered
    // with YouTube's page, which the preview kept.
    'an embedded YouTube video, once YouTube is blocked' => ['https://www.redgifs.com/watch/aloop', 'youtube.com', ['webpage_url' => 'https://www.youtube.com/watch?v=jNQXAC9IVRw']],
]);

it('refuses a youtu.be link once YouTube is blocked, as YouTube\'s own, or youtu.be alone', function (string $site) {
    blockImportsFrom($site);
    $runner = ytDlpStandIn(ytDlpVideoJson());

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://youtu.be/jNQXAC9IVRw')
        ->assertSee(__('import.errors.domain_blocked'));

    expect($runner->calls)->toBe([]);
})->with([
    'YouTube' => 'youtube.com',
    'youtu.be alone' => 'youtu.be',
]);

it('downloads nothing from a site blocked after the link was posted, and fails the post\'s media for good', function () {
    $runner = ytDlpStandIn();
    $post = app(CreatePostAction::class)->handle(User::factory()->create(), new CreatePostData(title: 'Blocked since', videoUrl: 'https://www.redgifs.com/watch/aloop'));
    blockImportsFrom('redgifs.com');

    app()->call([new ImportVideoAssetJob((int) $post->image_asset_id), 'handle']);

    expect(MediaAsset::query()->findOrFail($post->image_asset_id)->status)->toBe(MediaStatus::Failed)
        ->and(collect($runner->calls)->where('tool', MediaTool::YtDlp))->toBeEmpty();
});
