<?php

use App\Actions\Import\StoreImportedImageAction;
use App\Enums\MediaStatus;
use App\Enums\PostStatus;
use App\Jobs\ImportVideoAssetJob;
use App\Livewire\Feed\UploadPostForm;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\User;
use App\Support\Import\ImportHttpTransport;
use App\Support\Import\ImportTransportResponse;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * The upload form's link: a picture's, a video's, or a post's on another
 * site, from which its video, GIF or photo is taken.
 */

beforeEach(function () {
    bindFakeHostResolver([
        'x.com' => ['104.244.42.1'],
        'cdn.syndication.twimg.com' => ['151.101.0.157'],
        'pbs.twimg.com' => ['151.101.64.159'],
        'video.twimg.com' => ['151.101.128.158'],
        'videos.example' => ['93.184.216.40'],
    ]);
    Http::preventStrayRequests();
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
});

/** X's answer for a post that leads with a video, or with a photo. */
function xPostCarrying(string $type): string
{
    return xSyndicatedPost(['id_str' => '7', 'mediaDetails' => [$type === 'video'
        ? ['type' => 'video', 'indices' => [0, 0], 'media_url_https' => 'https://pbs.twimg.com/ext_tw_video_thumb/1/pu/img/thumb.jpg', 'video_info' => ['variants' => [
            ['content_type' => 'video/mp4', 'bitrate' => 2176000, 'url' => 'https://video.twimg.com/ext_tw_video/1/pu/vid/avc1/720x1280/b.mp4'],
        ]]]
        : ['type' => 'photo', 'indices' => [0, 0], 'media_url_https' => 'https://pbs.twimg.com/media/Photo1.jpg'],
    ]]);
}

it('takes the video a post on X leads with: a draft that downloads it, its link kept as the source', function () {
    Http::fake(['cdn.syndication.twimg.com/*' => Http::response(xPostCarrying('video'), 200)]);

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'From X')
        ->set('importedImageUrl', 'https://x.com/someone/status/7')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitError', null)
        ->assertDispatched('toast', message: __('ui.upload.success_video_processing'));

    $post = Post::query()->sole();
    $asset = MediaAsset::query()->findOrFail($post->image_asset_id);

    expect($post->status)->toBe(PostStatus::Draft)
        ->and($post->source_url)->toBe('https://x.com/someone/status/7')
        ->and($asset->status)->toBe(MediaStatus::Processing)
        ->and($asset->metadata['import']['url'])->toBe('https://video.twimg.com/ext_tw_video/1/pu/vid/avc1/720x1280/b.mp4');
    Queue::assertPushed(ImportVideoAssetJob::class);
});

it('refuses a previewed post\'s video once the site its video is on is blocked, though the post\'s site is not', function () {
    Http::fake(['cdn.syndication.twimg.com/*' => Http::response(xPostCarrying('video'), 200)]);

    $form = Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://x.com/someone/status/7')
        ->assertSet('linkPreview.video', true);

    // Blocked after the preview read it: the post is not read again on submit.
    blockImportsFrom('video.twimg.com');

    $form->set('title', 'From X')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.domain_blocked'));

    expect(Post::query()->count())->toBe(0);
    Queue::assertNotPushed(ImportVideoAssetJob::class);
});

it('reads a post\'s link over plain http as the post it is', function () {
    Http::fake(['cdn.syndication.twimg.com/*' => Http::response(xPostCarrying('video'), 200)]);

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'From X')
        ->set('importedImageUrl', 'http://x.com/someone/status/7')
        ->call('submit')
        ->assertSet('submitError', null);

    expect(Post::query()->sole()->source_url)->toBe('https://x.com/someone/status/7');
});

it('takes the photo of a post that leads with one, as a picture fetched now', function () {
    Http::fake(['cdn.syndication.twimg.com/*' => Http::response(xPostCarrying('photo'), 200)]);
    $this->mock(StoreImportedImageAction::class, function ($mock): void {
        $mock->shouldReceive('download')->once()->with('https://pbs.twimg.com/media/Photo1?format=jpg&name=large')
            ->andReturn(UploadedFile::fake()->image('photo.jpg', 800, 600));
        $mock->shouldReceive('cleanup')->once();
    });

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A photo from X')
        ->set('importedImageUrl', 'https://x.com/someone/status/7')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitError', null);

    expect(Post::query()->sole()->source_url)->toBe('https://x.com/someone/status/7');
    Queue::assertNotPushed(ImportVideoAssetJob::class);
});

it('shows a link to an animated GIF\'s file as the GIF itself before posting, as a GIF chosen from the computer shows, not as a video', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://videos.example/loop.gif')
        ->assertHasNoErrors()
        ->assertSet('linkPreview', ['video' => false, 'image' => 'https://videos.example/loop.gif', 'play' => null, 'duration' => null])
        ->assertSeeHtml('src="https://videos.example/loop.gif"')
        ->assertDontSeeHtml('data-testid="upload-link-preview-video"');

    // A video file's link is said to be a video, and plays as it is, as a video chosen from the computer does.
    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://videos.example/clip.mp4')
        ->assertSet('linkPreview', ['video' => true, 'image' => null, 'play' => 'https://videos.example/clip.mp4', 'duration' => null])
        ->assertSeeHtml('data-testid="upload-link-video"')
        ->assertSeeHtml('src="https://videos.example/clip.mp4"');
    Http::assertNothingSent();
});

it('keeps a video link\'s still in its place when the site will not let another page play the video', function () {
    // X's post: its video's own address, and a still, as its reader gives them.
    Http::fake(['cdn.syndication.twimg.com/*' => Http::response(xSyndicatedPost([
        'mediaDetails' => [[
            'type' => 'video',
            'media_url_https' => 'https://pbs.twimg.com/ext_tw_video_thumb/1/pu/img/still.jpg',
            'video_info' => ['variants' => [['content_type' => 'video/mp4', 'bitrate' => 2176000, 'url' => 'https://video.twimg.com/ext_tw_video/1/pu/vid/avc1/720x1280/b.mp4']]],
        ]],
    ]))]);

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://x.com/someone/status/7')
        ->assertHasNoErrors()
        ->assertSet('linkPreview.play', 'https://video.twimg.com/ext_tw_video/1/pu/vid/avc1/720x1280/b.mp4')
        // The video plays while it may; refused, its still shows instead, never nothing.
        ->assertSeeHtml('x-on:error="playable = false"')
        ->assertSeeHtml('data-testid="upload-link-video-still"');
});

it('says a post on X whose video is past the limit is too long as the link is read, and shows a shorter one\'s length', function () {
    $post = fn (int $millis): string => xSyndicatedPost(['id_str' => '7', 'mediaDetails' => [[
        'type' => 'video',
        'media_url_https' => 'https://pbs.twimg.com/ext_tw_video_thumb/1/pu/img/still.jpg',
        'video_info' => ['duration_millis' => $millis, 'variants' => [['content_type' => 'video/mp4', 'bitrate' => 2176000, 'url' => 'https://video.twimg.com/ext_tw_video/1/pu/vid/avc1/720x1280/b.mp4']]],
    ]]]);
    Http::fake(['cdn.syndication.twimg.com/*' => Http::sequence()->push($post(108530))->push($post(45000)), 'pbs.twimg.com/*' => Http::response('', 404)]);

    // 1:48, refused as it is read: its still is not even fetched.
    $form = Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://x.com/someone/status/7')
        ->assertHasErrors(['importedImageUrl' => __('ui.upload.error_video_too_long', ['seconds' => 90])])
        ->assertSet('linkPreview', null);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'pbs.twimg.com'));

    // 0:45 is shown with its length.
    $form->call('previewLink', 'https://x.com/someone/status/8')
        ->assertHasNoErrors()
        ->assertSet('linkPreview.duration', '0:45');
});

it('shows a video link\'s still as the copy it fetched, which no site can refuse another page', function () {
    Storage::fake('tmp-for-tests');
    bindFakeHostResolver([
        'x.com' => ['104.244.42.1'],
        'cdn.syndication.twimg.com' => ['151.101.0.157'],
        'pbs.twimg.com' => ['151.101.64.159'],
        'video.twimg.com' => ['151.101.128.158'],
    ]);
    // X's post, then its video's still, each fetched once.
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'application/json'], xSyndicatedPost([
            'mediaDetails' => [[
                'type' => 'video',
                'media_url_https' => 'https://pbs.twimg.com/ext_tw_video_thumb/1/pu/img/still.jpg',
                'video_info' => ['variants' => [['content_type' => 'video/mp4', 'bitrate' => 2176000, 'url' => 'https://video.twimg.com/ext_tw_video/1/pu/vid/avc1/720x1280/b.mp4']]],
            ]],
        ])),
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(720, 1280)),
    ]));

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://x.com/someone/status/7')
        ->assertHasNoErrors()
        ->assertSet('linkPreview.image', fn (string $still): bool => str_contains($still, 'preview-file'))
        ->assertSet('linkPreview.play', 'https://video.twimg.com/ext_tw_video/1/pu/vid/avc1/720x1280/b.mp4');
});

it('shows a video link with no still as a video all the same, saying it will be taken when posted', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('linkPreview', ['video' => true, 'image' => null, 'play' => null, 'duration' => '0:09'])
        ->assertSeeHtml('data-testid="upload-link-video-placeholder"')
        ->assertSee(__('ui.upload.link_preview_video_taken'))
        ->assertSeeText(__('ui.upload.link_preview_video').' · 0:09');
});

it('says a video\'s or a GIF\'s file over plain http will be taken, naming no address a page over https may not show', function (string $file) {
    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', "http://videos.example/{$file}")
        ->assertHasNoErrors()
        ->assertSet('linkPreview', ['video' => true, 'image' => null, 'play' => null, 'duration' => null])
        ->assertSeeText(__('ui.upload.link_preview_video_taken'));
})->with(['clip.mp4', 'loop.gif']);

it('posts a picture\'s link over plain http, given by its server\'s bare address', function () {
    Storage::fake('tmp-for-tests');
    $transport = new ScriptedImportHttpTransport([new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480))]);
    app()->instance(ImportHttpTransport::class, $transport);

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'http://93.184.216.40/p/photo.jpg')
        ->assertHasNoErrors()
        ->set('title', 'Over plain http')
        ->set('importedImageUrl', 'http://93.184.216.40/p/photo.jpg')
        ->call('submit')
        ->assertSet('submitError', null);

    expect(Post::query()->sole()->imageAsset->takenFrom())->toBe('http://93.184.216.40/p/photo.jpg')
        ->and($transport->calls)->toHaveCount(1);
});

it('reads a picture\'s link again when the copy its preview fetched is gone', function () {
    Storage::fake('tmp-for-tests');
    $picture = fn (): ImportTransportResponse => new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480));
    $transport = new ScriptedImportHttpTransport([$picture(), $picture()]);
    app()->instance(ImportHttpTransport::class, $transport);

    $form = Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'http://93.184.216.40/p/photo.jpg')
        ->call('previewLink', 'http://93.184.216.40/p/photo.jpg');
    expect($transport->calls)->toHaveCount(1);

    Storage::disk('tmp-for-tests')->delete(Storage::disk('tmp-for-tests')->allFiles());
    $form->call('previewLink', 'http://93.184.216.40/p/photo.jpg')
        ->assertHasNoErrors()
        ->assertSet('linkPreview.image', fn (?string $image): bool => str_contains((string) $image, 'preview-file'));

    expect($transport->calls)->toHaveCount(2);
});

it('fetches a picture\'s link once, as it is read, says at once what will not come, and posts the copy it fetched', function () {
    // Where Livewire keeps its temporary uploads under test: the fetched picture's copy goes there.
    Storage::fake('tmp-for-tests');
    Storage::fake('public');
    bindFakeHostResolver(['images.example' => ['93.184.216.41']]);
    $transport = new ScriptedImportHttpTransport([
        new ImportTransportResponse(404, ['content-type' => 'text/html'], 'gone'),
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480)),
    ]);
    app()->instance(ImportHttpTransport::class, $transport);

    $form = Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        // Nothing at the link: said by the field at once, no preview.
        ->call('previewLink', 'https://images.example/missing.jpg')
        ->assertHasErrors('importedImageUrl')
        ->assertSet('linkPreview', null)
        ->assertSet('linkedPicture', '')
        // A picture: its copy is the preview.
        ->call('previewLink', 'https://images.example/dish.jpg')
        ->assertHasNoErrors()
        ->assertSet('linkedPicture', fn (string $file): bool => $file !== '')
        ->assertSet('linkPreview.image', fn (string $preview): bool => str_contains($preview, 'preview-file'));

    // Posted as the copy: the picture is not fetched again.
    $form->set('title', 'A dish')
        ->set('importedImageUrl', 'https://images.example/dish.jpg')
        ->call('submit')
        ->assertSet('submitError', null);

    expect(Post::query()->sole()->imageAsset)->width->toBe(640)->height->toBe(480)
        ->and($transport->calls)->toHaveCount(2);
});

it('takes a direct link to a video file, and fetches nothing while posting', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A clip')
        ->set('importedImageUrl', 'https://videos.example/clip.mp4')
        ->call('submit')
        ->assertHasNoErrors();

    expect(MediaAsset::query()->sole()->metadata['import']['url'])->toBe('https://videos.example/clip.mp4');
    Queue::assertPushed(ImportVideoAssetJob::class);
    Http::assertNothingSent();
});

it('says a link with nothing to take cannot be imported', function () {
    Http::fake(['cdn.syndication.twimg.com/*' => Http::response(xSyndicatedPost(['id_str' => '8', 'mediaDetails' => []]), 200)]);

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'Nothing here')
        ->set('importedImageUrl', 'https://x.com/someone/status/8')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.unsupported'));

    expect(Post::query()->count())->toBe(0);
});

it('tells the author what a link may be', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->assertSee(__('ui.upload.media_url_hint'));
});

it('counts links before fetching anything, and keeps a post\'s link without its query as the source', function () {
    config(['rate_limits.link_import.max_attempts' => 1]);
    Http::fake(['cdn.syndication.twimg.com/*' => Http::response(xPostCarrying('video'), 200)]);
    $author = User::factory()->create();

    Livewire::actingAs($author)
        ->test(UploadPostForm::class)
        ->set('title', 'From X')
        ->set('importedImageUrl', 'https://x.com/someone/status/7?s=20&t=tracking')
        ->call('submit')
        ->assertSet('submitError', null);

    expect(Post::query()->sole()->source_url)->toBe('https://x.com/someone/status/7');

    Livewire::actingAs($author)
        ->test(UploadPostForm::class)
        ->set('title', 'Again')
        ->set('importedImageUrl', 'https://x.com/someone/status/9')
        ->call('submit')
        ->assertSet('submitError', __('ui.rate_limit.uploading'));

    Http::assertSentCount(1);
});

it('names no source for a link to a file or a page that is not a social post', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A clip')
        ->set('importedImageUrl', 'https://videos.example/clip.mp4')
        ->call('submit')
        ->assertHasNoErrors();

    expect(Post::query()->sole()->source_url)->toBeNull();
});

it('tries a link to no file and no known site\'s post as a picture\'s, as it always did', function () {
    bindFakeHostResolver(['images.example' => ['93.184.216.41']]);
    // The page answers with no Open Graph tags: nothing else to take.
    Http::fake(['images.example/*' => Http::response('<html><head></head><body></body></html>', 200, ['Content-Type' => 'text/html'])]);
    $this->mock(StoreImportedImageAction::class, function ($mock): void {
        $mock->shouldReceive('download')->once()->with('https://images.example/photo/123?w=1200')
            ->andReturn(UploadedFile::fake()->image('photo.jpg', 800, 600));
        $mock->shouldReceive('cleanup')->once();
    });

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'An image CDN link')
        ->set('importedImageUrl', 'https://images.example/photo/123?w=1200')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitError', null);

    expect(Post::query()->sole()->source_url)->toBeNull();
});

it('posts a picture\'s link again with where it came from after a failed submit, from the copy its preview fetched', function () {
    Storage::fake('public');
    Storage::fake('tmp-for-tests');
    bindFakeHostResolver(['images.example' => ['93.184.216.41']]);
    // Fetched for the preview, and again by the retry, which reads a link that failed to post afresh.
    $transport = new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480)),
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480)),
    ]);
    app()->instance(ImportHttpTransport::class, $transport);
    $form = Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://images.example/dish.jpg')
        ->set('title', 'A dish')
        ->set('importedImageUrl', 'https://images.example/dish.jpg');

    // Refused at the last step: the copy stays for the retry, never in the form's own picture.
    config(['rate_limits.upload.max_attempts' => 0]);
    $form->call('submit')->assertSet('image', null)->assertSet('linkedPicture', fn (string $file): bool => $file !== '');
    expect(Post::query()->count())->toBe(0);

    config(['rate_limits.upload.max_attempts' => 100]);
    RateLimiter::clear('upload');
    $form->call('submit')->assertSet('submitError', null)->assertSet('linkedPicture', '');

    // Posted from the link, with where it came from — never as a file of its own — and its copy let go.
    expect(Post::query()->sole()->imageAsset->metadata['origin']['link'])->toBe('https://images.example/dish.jpg')
        ->and(array_filter(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'), fn (string $file): bool => ! str_ends_with($file, '.json')))->toBe([]);
});

it('lets the copy of a link\'s picture go with the cross, and what was said on submit with it', function () {
    Storage::fake('tmp-for-tests');
    bindFakeHostResolver(['images.example' => ['93.184.216.41']]);
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480))]));

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://images.example/dish.jpg')
        ->set('submitError', 'Could not fetch this URL.')
        ->call('forgetMedia')
        ->assertSet('linkedPicture', '')
        ->assertSet('submitError', null);

    expect(array_filter(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'), fn (string $file): bool => ! str_ends_with($file, '.json')))->toBe([]);
});
