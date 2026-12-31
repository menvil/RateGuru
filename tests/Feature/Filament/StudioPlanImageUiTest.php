<?php

use App\Actions\Import\StoreImportedImageAction;
use App\Actions\Studio\UpdateStudioPlanAction;
use App\Data\Studio\StudioPlanData;
use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Enums\MediaKind;
use App\Enums\MediaVariantName;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioPlanStatus;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Jobs\GenerateMediaVariantsJob;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Livewire\Admin\StudioPlanImageAnalysisCard;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\ProjectSettings;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Services\Media\Exceptions\ImageDecodeException;
use App\Services\Media\ImageIngestor;
use App\Services\Media\ImageIngestPolicy;
use App\Services\Media\ImageInput;
use App\Services\Media\NormalizedImage;
use App\Support\Import\ImportHttpTransport;
use App\Support\Import\ImportTransportResponse;
use App\Support\Settings\ProjectSettingsManager;
use Database\Factories\StudioPlanImageAnalysisFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\FileUploadController;
use Livewire\Livewire;

/**
 * The Post step's media: a photo from the computer, a direct link or a
 * social post is stored on the plan the moment it arrives — no Save — through
 * the plan's own action, and its analysis is asked for at once; replaced or
 * removed, the old photo goes to the media lifecycle and its analysis out of
 * view. The texts typed stay as typed and unsaved, the next Save is no
 * conflict with the photo, an upload reported twice is stored once, and an
 * old editor never puts a photo over a newer one.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

it('stores a JPEG, PNG or WebP photo the moment it is uploaded, owned by the administrator, with no Save', function (string $name, string $mime) {
    $plan = StudioPlan::factory()->create(['title' => 'Saved title']);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->upload('photo', [UploadedFile::fake()->image($name, 320, 200)])
        ->assertHasNoErrors()
        ->assertSet('photo', null)
        ->assertSet('lockVersion', 2)
        // The browser is told there is a photo now, to show in place of the file it chose.
        ->assertDispatched('rg-studio-photo-kept', saved: true)
        ->assertNotDispatched('rg-admin-toast');

    $asset = $plan->fresh()->imageAsset;

    expect($asset)->kind->toBe(MediaKind::PostImage)->mime_type->toBe($mime)->owner_user_id->toBe($this->admin->id)
        ->and($plan->fresh()->only(['title', 'lock_version']))->toBe(['title' => 'Saved title', 'lock_version' => 2])
        // Its rating is said on a line of its own (StudioPlanMediaRating), never among what it is.
        ->and($page->viewData('shownPhoto'))->toMatchArray(['name' => $name, 'details' => ['320 × 200', $page->viewData('shownPhoto')['details'][1], $mime], 'rating' => 'unknown'])
        ->and($page->viewData('shownPhoto')['url'])->not->toBeNull()
        ->and($page->viewData('analysisImageId'))->toBe($asset->id);

    // The photo is no change to the draft: nothing is left unsaved for it.
    expect($page->get('saved'))->not->toHaveKeys(['photo', 'imageUrl', 'removeImage']);
    Queue::assertPushed(GenerateMediaVariantsJob::class, 1);
})->with([
    'a JPEG' => ['harbour.jpg', 'image/jpeg'],
    'a PNG' => ['harbour.png', 'image/png'],
    'a WebP' => ['harbour.webp', 'image/webp'],
]);

it('refuses a file too large or of a kind the site does not take as soon as it is chosen, storing and analysing nothing', function (Closure $file, string $message) {
    configureStudioImageAnalysis();
    config(['uploads.images.max_kilobytes' => 1]);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('photo', $file())
        ->assertHasErrors('photo')
        ->assertSee('Upload failed.')
        ->assertSee($message)
        ->assertSet('photo', null)
        ->assertSet('lockVersion', 1);

    expect($plan->fresh()->image_asset_id)->toBeNull()
        ->and(MediaAsset::query()->exists())->toBeFalse()
        ->and(StudioPlanImageAnalysis::query()->exists())->toBeFalse();
    Queue::assertNothingPushed();
})->with([
    'too large' => [fn () => UploadedFile::fake()->image('big.jpg', 1600, 1600), 'Choose an image of 1 KB or less.'],
    'not an image or a video' => [fn () => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'), 'Choose a JPEG, PNG or WebP image, an MP4, MOV or WebM video, or a GIF.'],
]);

it('says by the drop zone when the image cannot be read, storing and analysing nothing', function () {
    configureStudioImageAnalysis();
    app()->instance(ImageIngestor::class, new class implements ImageIngestor
    {
        public function ingest(ImageInput $input, ImageIngestPolicy $policy): NormalizedImage
        {
            throw ImageDecodeException::couldNotDecode();
        }
    });
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('photo', UploadedFile::fake()->image('broken.jpg', 64, 64))
        ->assertHasErrors(['photo' => 'This image can’t be used. Choose another JPEG, PNG or WebP image.'])
        ->assertSet('lockVersion', 1)
        ->assertNotDispatched('rg-studio-photo-kept');

    expect($plan->fresh()->image_asset_id)->toBeNull()
        ->and(MediaAsset::query()->exists())->toBeFalse()
        ->and(Storage::disk('public')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
});

it('asks for one analysis of the photo it stores, with nothing typed saved for it, and the next Save no conflict', function () {
    configureStudioImageAnalysis();
    $plan = StudioPlan::factory()->create(['title' => 'Saved title']);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postTitle', 'Typed, not saved yet')
        ->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)])
        ->assertHasNoErrors()
        ->assertSet('postTitle', 'Typed, not saved yet')
        ->assertSet('lockVersion', 2)
        ->assertSet('stale', false);

    $analysis = StudioPlanImageAnalysis::query()->sole();

    expect($analysis)->status->toBe(StudioImageAnalysisStatus::Queued)->source_image_asset_id->toBe($plan->fresh()->image_asset_id)
        // The title is still the saved one, and still counts as unsaved.
        ->and($plan->fresh()->title)->toBe('Saved title')
        ->and($page->get('saved')['title'])->toBe('Saved title');
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
    Http::assertNothingSent();

    $page->call('save')->assertHasNoErrors()->assertSet('stale', false)->assertDispatched('rg-admin-toast', message: 'Draft saved', tone: 'success');

    expect($plan->fresh())->title->toBe('Typed, not saved yet')->lock_version->toBe(3)->image_asset_id->toBe($analysis->source_image_asset_id);
});

it('shows the new photo\'s analysis card at once, waiting for the analysis', function () {
    configureStudioImageAnalysis();
    $plan = StudioPlan::factory()->create();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)]);

    Livewire::test(StudioPlanImageAnalysisCard::class, ['planId' => $plan->id, 'imageAssetId' => $page->viewData('analysisImageId')])
        ->assertSee('Waiting for analysis…')
        ->assertSee('Analysing')
        ->assertSee('harbour.jpg')
        ->assertSeeHtml('wire:poll.'.StudioPlanImageAnalysisCard::POLL_SECONDS.'s')
        ->assertDontSeeHtml('.visible');
});

it('replaces the photo with the next one chosen, releasing the old one and analysing the new one alone', function () {
    configureStudioImageAnalysis();
    $plan = StudioPlan::factory()->create();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->upload('photo', [UploadedFile::fake()->image('first.jpg', 64, 64)]);
    $first = $plan->fresh()->imageAsset;
    StudioPlanImageAnalysis::query()->sole()->forceFill([
        'status' => StudioImageAnalysisStatus::Completed,
        'result' => StudioPlanImageAnalysisFactory::description(),
        'finished_at' => now(),
    ])->save();

    $page->upload('photo', [UploadedFile::fake()->image('second.jpg', 80, 80)])
        ->assertHasNoErrors()
        ->assertSet('lockVersion', 3)
        ->assertSet('replacedPhoto', 'first.jpg')
        ->assertSee('Replaced first.jpg. The analysis runs again for the new photo.');

    $second = $plan->fresh()->imageAsset;

    expect($second->id)->not->toBe($first->id)
        ->and(MediaAsset::withTrashed()->find($first->id)->trashed())->toBeTrue()
        // The old photo's result is gone with it: the attempt is the new photo's.
        ->and(StudioPlanImageAnalysis::query()->sole())
        ->source_image_asset_id->toBe($second->id)
        ->status->toBe(StudioImageAnalysisStatus::Queued)
        ->result->toBeNull();
    Storage::disk('public')->assertExists($first->path);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);
});

it('stores an upload reported twice once, and analyses it once', function () {
    configureStudioImageAnalysis();
    $plan = StudioPlan::factory()->create();
    // What the browser's upload leaves behind: one stored temporary file, by its signed name.
    FileUploadConfiguration::storage();
    $uploaded = (new FileUploadController)->validateAndStore([UploadedFile::fake()->image('once.jpg', 64, 64)], FileUploadConfiguration::disk());

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->call('_finishUpload', 'photo', $uploaded, false)
        ->call('_finishUpload', 'photo', $uploaded, false)
        ->assertHasNoErrors()
        ->assertSet('lockVersion', 2);

    expect(MediaAsset::withTrashed()->count())->toBe(1)
        ->and($plan->fresh()->lock_version)->toBe(2);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('keeps the photo saved when OpenAI fails, saying so in the analysis alone', function () {
    configureStudioImageAnalysis();
    // Only the photo's variants are held back; the analysis runs as it is pushed.
    Queue::fake([GenerateMediaVariantsJob::class]);
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Server error']], 500)]);
    $plan = StudioPlan::factory()->create();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)])
        ->assertHasNoErrors()
        ->assertNotDispatched('rg-admin-toast');

    expect($plan->fresh()->image_asset_id)->not->toBeNull()
        ->and(StudioPlanImageAnalysis::query()->sole()->status)->toBe(StudioImageAnalysisStatus::Failed);
    Http::assertSentCount(1);

    Livewire::test(StudioPlanImageAnalysisCard::class, ['planId' => $plan->id, 'imageAssetId' => $page->viewData('analysisImageId')])
        ->assertSee('OpenAI could not be reached. Try again later.')
        ->assertSee('Try again');
});

it('stores the photo with analysis not configured, asking for none', function () {
    configureStudioImageAnalysis(['api_key' => null]);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)])
        ->assertHasNoErrors()
        ->assertSet('lockVersion', 2)
        ->assertDontSee('The analysis runs again');

    expect($plan->fresh()->image_asset_id)->not->toBeNull()
        ->and(StudioPlanImageAnalysis::query()->exists())->toBeFalse();
    Queue::assertNotPushed(AnalyzeStudioPlanImageJob::class);
});

it('lets an old editor put no photo over a newer one, nor take it for its own', function () {
    configureStudioImageAnalysis();
    $plan = StudioPlan::factory()->create();
    $old = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->upload('photo', [UploadedFile::fake()->image('newer.jpg', 64, 64)]);
    $newer = $plan->fresh()->image_asset_id;

    // The older upload arrives last, from an editor drawn before the newer one.
    $old->upload('photo', [UploadedFile::fake()->image('older.jpg', 64, 64)])
        ->assertSet('stale', true)
        ->assertSet('lockVersion', 1)
        ->assertDispatched('rg-admin-toast', message: 'Someone saved this draft after you opened it, so the photo wasn’t saved.', tone: 'error');

    expect($plan->fresh()->image_asset_id)->toBe($newer)
        ->and(MediaAsset::query()->count())->toBe(1)
        ->and(StudioPlanImageAnalysis::query()->sole()->source_image_asset_id)->toBe($newer);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('keeps another administrator\'s saved texts when a photo comes from an editor drawn before them', function () {
    $plan = StudioPlan::factory()->create(['title' => 'Before']);
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    app(UpdateStudioPlanAction::class)->handle(User::factory()->admin()->create(), $plan, new StudioPlanData(title: 'Theirs'), 1);

    $page->upload('photo', [UploadedFile::fake()->image('mine.jpg', 64, 64)])->assertSet('stale', true);

    expect($plan->fresh())->title->toBe('Theirs')->image_asset_id->toBeNull()->lock_version->toBe(2);
});

it('lets the administrator mark the draft\'s photo SFW or NSFW, over the classifiers', function () {
    $plan = StudioPlan::factory()->create();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->upload('photo', [UploadedFile::fake()->image('photo.jpg', 64, 64)]);

    $page->assertSeeHtml('data-testid="studio-photo-rate-nsfw"')
        ->call('setPhotoContentRating', 'nsfw', $plan->fresh()->image_asset_id)
        ->assertSee('NSFW · set by a moderator')
        ->assertDontSeeHtml('data-testid="studio-photo-rate-nsfw"')
        ->assertSeeHtml('data-testid="studio-photo-rate-sfw"');

    expect($plan->fresh()->imageAsset)
        ->content_rating->toBe(ContentRating::Nsfw)
        ->content_rating_source->toBe(ContentRatingSource::Moderator);
});

it('rates no photo but the one the editor showed, on a plan still being drafted', function (Closure $meanwhile) {
    $plan = StudioPlan::factory()->create();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->upload('photo', [UploadedFile::fake()->image('photo.jpg', 64, 64)]);
    $shown = $plan->fresh()->image_asset_id;
    $meanwhile($plan->fresh());

    $page->call('setPhotoContentRating', 'nsfw', $shown)->assertDispatched('rg-admin-toast');

    expect(MediaAsset::query()->whereKey($shown)->value('content_rating'))->toBe(ContentRating::Unknown);
})->with([
    'another photo put in' => [fn (StudioPlan $plan) => $plan->forceFill(['image_asset_id' => MediaAsset::factory()->create()->id])->save()],
    'the plan approved' => [fn (StudioPlan $plan) => $plan->forceFill(['status' => StudioPlanStatus::Approved])->save()],
]);

it('takes the photo off at once, releasing it to the media lifecycle', function () {
    configureStudioImageAnalysis();
    $plan = StudioPlan::factory()->create();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->upload('photo', [UploadedFile::fake()->image('photo.jpg', 64, 64)]);
    $asset = $plan->fresh()->imageAsset;

    $page->call('removePhoto')
        ->assertSet('lockVersion', 3)
        ->assertDispatched('rg-studio-photo-kept', saved: false)
        ->assertDispatched('rg-admin-toast', message: 'Photo removed from this draft', tone: 'info')
        ->assertViewHas('shownPhoto', null)
        ->assertViewHas('analysisImageId', null)
        ->assertSee('Drop a photo or video here');

    expect($plan->fresh()->image_asset_id)->toBeNull()
        ->and(MediaAsset::withTrashed()->find($asset->id)->trashed())->toBeTrue();
    Storage::disk('public')->assertExists($asset->path);
});

it('shows the saved photo at a variant\'s size when one is on disk', function () {
    $plan = StudioPlan::factory()->withImage()->create();
    $variant = MediaVariant::factory()->named(MediaVariantName::PostFeed1280)->create(['media_asset_id' => $plan->image_asset_id, 'disk' => 'public', 'path' => 'post-images/feed-1280.webp']);
    Storage::disk('public')->put($variant->path, 'smaller');

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->assertViewHas('shownPhoto', fn (array $photo): bool => str_ends_with((string) $photo['url'], 'post-images/feed-1280.webp'))
        ->assertDontSee('Replace')
        ->assertSeeHtml('data-testid="studio-plan-media-remove"')
        ->assertSeeHtml('aria-label="Remove from draft"');
});

it('hands a dropped file and a picked one to the same upload, and saves nothing on Save for either', function () {
    $html = Livewire::test(EditStudioPlan::class, ['record' => StudioPlan::factory()->create()->id])->html();

    expect($html)
        ->toContain('x-on:drop.prevent="send($event.dataTransfer?.files?.[0])"')
        ->toContain('x-on:change="send($event.target.files[0]); $event.target.value = \'\'"')
        ->toContain('x-data="rgAdminStudioMedia(')
        // Nothing binds the file to the draft: the upload is the only way in.
        ->not->toContain('wire:model="photo"')
        ->not->toContain('Save the draft first')
        // Both go to the media's own upload (rgAdminStudioMedia).
        ->and((string) file_get_contents(resource_path('js/admin/studio-plan.js')))->toContain("this.\$wire.upload('photo', file");
});

it('imports a photo from a direct link without Save, through the safe importer, leaving no temporary file and the post\'s source untouched', function () {
    configureStudioImageAnalysis();
    bindFakeHostResolver();
    $transport = new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/png'], jpegMarkerBytes(300, 200)),
    ]);
    app()->instance(ImportHttpTransport::class, $transport);
    $plan = StudioPlan::factory()->create(['source_url' => 'https://example.com/story']);
    $temporary = glob(sys_get_temp_dir().'/rg_import_*') ?: [];

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageSource', 'link')
        ->set('imageUrl', ' https://example.com/photo.png ')
        ->call('importImage', 'link')
        ->assertHasNoErrors()
        ->assertSet('imageUrl', '')
        ->assertSet('lockVersion', 2);

    expect($plan->fresh()->imageAsset)->width->toBe(300)->height->toBe(200)
        ->and($plan->fresh()->source_url)->toBe('https://example.com/story')
        // The link it was taken from stays on the file, for moderators to open.
        ->and($plan->fresh()->imageAsset->takenFrom())->toBe('https://example.com/photo.png')
        ->and(glob(sys_get_temp_dir().'/rg_import_*') ?: [])->toBe($temporary)
        ->and(StudioPlanImageAnalysis::query()->sole()->source_image_asset_id)->toBe($plan->fresh()->image_asset_id);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);

    // The same address again — pasted twice, or sent again — is not fetched again.
    $page->set('imageUrl', 'https://example.com/photo.png')->call('importImage', 'link')->assertHasNoErrors();

    expect($transport->calls)->toHaveCount(1)
        ->and(MediaAsset::query()->count())->toBe(1);
});

it('imports a link again after Reload when a draft saved meanwhile refused its photo', function () {
    bindFakeHostResolver();
    $transport = new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/png'], jpegMarkerBytes(300, 200)),
        new ImportTransportResponse(200, ['content-type' => 'image/png'], jpegMarkerBytes(300, 200)),
    ]);
    app()->instance(ImportHttpTransport::class, $transport);
    $plan = StudioPlan::factory()->create(['title' => 'Before']);
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    app(UpdateStudioPlanAction::class)->handle(User::factory()->admin()->create(), $plan, new StudioPlanData(title: 'Theirs'), 1);

    // Refused: the browser and the page both forget the address it came from.
    $page->set('imageUrl', 'https://example.com/photo.png')
        ->call('importImage', 'link')
        ->assertDispatched('rg-studio-import-failed', source: 'link')
        ->assertSet('importedFrom', '');

    expect($plan->fresh()->image_asset_id)->toBeNull();

    // So after Reload the same address is fetched again, and kept.
    $page->call('reload')
        ->set('imageUrl', 'https://example.com/photo.png')
        ->call('importImage', 'link')
        ->assertHasNoErrors();

    expect($transport->calls)->toHaveCount(2)
        ->and($plan->fresh()->imageAsset)->width->toBe(300);
});

it('imports nothing from a link that is no web address', function () {
    $importer = $this->mock(StoreImportedImageAction::class);
    $importer->shouldNotReceive('download');
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'ftp://example.com/a.jpg')
        ->call('importImage', 'link')
        ->assertHasErrors('imageUrl')
        ->assertSee('Paste the full link of an image, a video or a post, starting with https:// or http://.');

    expect($plan->fresh()->image_asset_id)->toBeNull();
});

it('says by the link when its site is blocked in Project settings, fetching nothing from it', function (string $url) {
    bindFakeHostResolver();
    ProjectSettings::factory()->create(['blocked_import_domains' => ['example.com']]);
    app(ProjectSettingsManager::class)->flush();
    $transport = new ScriptedImportHttpTransport([]);
    app()->instance(ImportHttpTransport::class, $transport);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', $url)
        ->call('importImage', 'link')
        ->assertHasErrors('imageUrl')
        ->assertSee('Links from this site are blocked in Project settings. Download the image and upload it instead.');

    expect($transport->calls)->toBe([])
        ->and($plan->fresh()->image_asset_id)->toBeNull();
})->with([
    'a picture\'s link' => ['https://cdn.example.com/photo.jpg'],
    'a post\'s link' => ['https://example.com/post/1'],
]);

it('cleans the imported file up even when the image is refused, says so by the link, and asks for no analysis', function () {
    configureStudioImageAnalysis();
    $file = UploadedFile::fake()->createWithContent('photo.jpg', 'not an image');
    $importer = $this->mock(StoreImportedImageAction::class);
    $importer->shouldReceive('download')->once()->with('https://example.com/photo.jpg')->andReturn($file);
    $importer->shouldReceive('cleanup')->once()->with($file);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'https://example.com/photo.jpg')
        ->call('importImage', 'link')
        ->assertHasErrors(['imageUrl' => 'The file at this link isn’t an image the site takes. Use a JPEG, PNG or WebP image.'])
        ->assertSet('imageUrl', 'https://example.com/photo.jpg')
        ->assertSee('Try again');

    expect($plan->fresh()->image_asset_id)->toBeNull();
    Queue::assertNotPushed(AnalyzeStudioPlanImageJob::class);
});

it('tries an address that failed again when it is given again, after the source was switched away and back', function () {
    $importer = $this->mock(StoreImportedImageAction::class);
    $importer->shouldReceive('download')->twice()->with('https://example.com/photo.jpg')->andThrow(new RuntimeException('Nothing there'));
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'https://example.com/photo.jpg')
        ->call('importImage', 'link')
        ->assertHasErrors('imageUrl')
        ->assertDispatched('rg-studio-import-failed', source: 'link')
        // Switching away and back clears the error, and Try again with it.
        ->set('imageSource', 'upload')
        ->set('imageSource', 'link')
        ->assertHasNoErrors()
        ->call('importImage', 'link')
        ->assertHasErrors('imageUrl');
});

it('says by the link when nothing can be downloaded from it, and tries the same address again on Try again', function () {
    bindFakeHostResolver();
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        new ImportTransportResponse(404, [], ''),
        new ImportTransportResponse(404, [], ''),
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(120, 90)),
    ]));
    $plan = StudioPlan::factory()->create();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'https://example.com/photo.jpg')
        ->call('importImage', 'link')
        ->assertHasErrors(['imageUrl' => 'No image could be downloaded from this link. Use a link to a JPEG, PNG or WebP file, or to a public post.'])
        ->assertSet('imageSource', 'link')
        ->assertSet('step', 'post');

    expect($plan->fresh()->image_asset_id)->toBeNull();

    // Sent again unchanged after it failed, it is tried again, and says so again
    // rather than clearing the error for nothing; Try again fetches it too.
    $page->call('importImage', 'link')
        ->assertHasErrors(['imageUrl' => 'No image could be downloaded from this link. Use a link to a JPEG, PNG or WebP file, or to a public post.']);
    $page->call('retryImport')->assertHasNoErrors();

    expect($plan->fresh()->imageAsset)->width->toBe(120);
});

it('imports a photo from a link over plain http, given by its server\'s bare address', function () {
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(120, 90)),
    ]));
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'http://93.184.216.40/p/photo.jpg')
        ->call('importImage', 'link')
        ->assertHasNoErrors();

    expect($plan->fresh()->imageAsset)->width->toBe(120)
        ->and($plan->fresh()->imageAsset->takenFrom())->toBe('http://93.184.216.40/p/photo.jpg');
});

it('says by the link why an address was not even asked, reporting no error of ours', function (string $url, string $said) {
    Exceptions::fake();
    bindFakeHostResolver(['inside.example' => ['10.0.0.5']]);
    $transport = new ScriptedImportHttpTransport([]);
    app()->instance(ImportHttpTransport::class, $transport);

    Livewire::test(EditStudioPlan::class, ['record' => StudioPlan::factory()->create()->id])
        ->set('imageUrl', $url)
        ->call('importImage', 'link')
        ->assertHasErrors(['imageUrl' => $said]);

    Exceptions::assertNothingReported();
    expect($transport->calls)->toBe([]);
})->with(function () {
    $unknown = 'The site of this link can’t be found. Check the address, or upload the file.';
    $refused = 'Nothing can be taken from this address. It isn’t a public web address on the usual port. Use another link, or upload the file.';

    return [
        'a picture on a site not found' => ['https://nowhere.invalid/photo.jpg', $unknown],
        'a page on a site not found' => ['https://nowhere.invalid/post/1', $unknown],
        'a picture inside the network' => ['http://inside.example/photo.jpg', $refused],
        'a page inside the network' => ['http://inside.example/post/1', $refused],
        'a picture on another port' => ['http://example.com:8080/photo.jpg', $refused],
    ];
});

it('imports the image of a public post without Save, from the one link field, and analyses it', function () {
    configureStudioImageAnalysis();
    bindFakeHostResolver();
    $transport = new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'text/html'], '<head><meta property="og:image" content="https://cdn.example.com/post.jpg"></head>'),
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(400, 300)),
    ]);
    app()->instance(ImportHttpTransport::class, $transport);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        // One block, as the site's own form has: the drop zone and one link field, no source to switch to.
        ->assertSee('Drop a photo or video here')
        ->assertSee('or paste a link')
        ->assertDontSee('Image source')
        ->assertDontSee('From social post')
        ->assertSee('Instagram')
        ->set('imageUrl', 'https://example.com/story')
        ->call('importImage', 'link')
        ->assertHasNoErrors()
        ->assertSet('imageUrl', '')
        ->assertSet('lockVersion', 2);

    expect($plan->fresh()->imageAsset)->width->toBe(400)->height->toBe(300)
        ->and(collect($transport->calls)->map(fn ($target) => $target->url)->all())->toBe(['https://example.com/story', 'https://cdn.example.com/post.jpg']);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('says which site a link is for, and takes "post" from an older page as the one link source', function () {
    Livewire::test(EditStudioPlan::class, ['record' => StudioPlan::factory()->create()->id])
        ->set('imageSource', 'post')
        ->assertSet('imageSource', 'link')
        ->set('imageUrl', 'https://www.instagram.com/p/C0ffee/')
        ->assertViewHas('detectedPlatform', 'Instagram')
        ->assertSee('Detected: Instagram post.')
        ->set('imageUrl', 'https://example.com/story')
        ->assertViewHas('detectedPlatform', null);
});

it('says so by the link when a post shows no image, or importing from links is switched off', function (Closure $arrange, string $message) {
    bindFakeHostResolver();
    $arrange();
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'https://example.com/story')
        ->call('importImage', 'link')
        ->assertHasErrors(['imageUrl' => $message]);

    expect($plan->fresh()->image_asset_id)->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'no image' => [fn () => app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'text/html'], '<head><title>Words only</title></head>'),
    ])), 'No image was found in this post. It may be private, or the site may not share it.'],
    'imports switched off' => [function () {
        ProjectSettings::factory()->create(['feature_flags' => ['allow_url_imports' => false]]);
        app(ProjectSettingsManager::class)->flush();
    }, 'Importing from links is switched off in Project settings.'],
]);

it('downloads nothing from a direct image link while importing from links is switched off', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['allow_url_imports' => false]]);
    app(ProjectSettingsManager::class)->flush();
    $transport = new ScriptedImportHttpTransport([]);
    app()->instance(ImportHttpTransport::class, $transport);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'https://example.com/a.jpg')
        ->call('importImage', 'link')
        ->assertHasErrors(['imageUrl' => 'Importing from links is switched off in Project settings.']);

    expect($transport->calls)->toBe([])
        ->and($plan->fresh()->image_asset_id)->toBeNull();
});

it('keeps the source on screen apart: switching it clears the other one\'s error', function () {
    Livewire::test(EditStudioPlan::class, ['record' => StudioPlan::factory()->create()->id])
        ->set('imageUrl', 'ftp://example.com/a.jpg')
        ->call('importImage', 'link')
        ->assertHasErrors('imageUrl')
        ->set('imageSource', 'upload')
        ->assertHasNoErrors()
        ->set('imageSource', 'anything else')
        ->assertSet('imageSource', 'upload');
});

it('imports a link it kept once more after the photo was removed or replaced by a file, never while it is still the photo', function (Closure $between) {
    bindFakeHostResolver();
    $transport = new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(300, 200)),
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(300, 200)),
    ]);
    app()->instance(ImportHttpTransport::class, $transport);
    $plan = StudioPlan::factory()->create();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'https://example.com/photo.jpg')
        ->call('importImage', 'link')
        ->set('imageUrl', 'https://example.com/photo.jpg')
        ->call('importImage', 'link');

    expect($transport->calls)->toHaveCount(1);

    $between($page)->assertSet('importedFrom', '');
    $page->set('imageUrl', 'https://example.com/photo.jpg')->call('importImage', 'link')->assertHasNoErrors();

    expect($transport->calls)->toHaveCount(2)
        ->and($plan->fresh()->imageAsset)->width->toBe(300);
})->with([
    'removed' => [fn ($page) => $page->call('removePhoto')],
    'replaced by a file' => [fn ($page) => $page->upload('photo', [UploadedFile::fake()->image('file.jpg', 64, 64)])],
]);

it('forgets in the browser what it sent once a photo is kept or removed, and learns whether there is one', function () {
    expect(Livewire::test(EditStudioPlan::class, ['record' => StudioPlan::factory()->create()->id])->html())
        ->toContain('x-on:rg-studio-photo-kept.window="imported = { link: \'\', post: \'\' }; saved = $event.detail.saved; if (! saved) previewing = false"')
        ->toContain('x-init="saved = false; watchStart()"');

    expect(Livewire::test(EditStudioPlan::class, ['record' => StudioPlan::factory()->withImage()->create()->id])->html())
        ->toContain('x-init="saved = true; watchStart()"');
});

it('keeps the choice of a new photo out of the way while a chosen file is on its way, and offers none beside a saved one', function () {
    $empty = Livewire::test(EditStudioPlan::class, ['record' => StudioPlan::factory()->create()->id])->html();
    $saved = Livewire::test(EditStudioPlan::class, ['record' => StudioPlan::factory()->withImage()->create()->id])->html();

    expect($empty)->toContain('x-show="! previewing"')
        ->and($empty)->toContain('rg-admin-studio__chooser')
        // A saved photo has its cross instead: taken off, the choice is back.
        ->and($saved)->not->toContain('rg-admin-studio__chooser')
        ->and($saved)->toContain('data-testid="studio-plan-media-remove"')
        // The chosen file's image is the browser's alone, so a redraw never takes its address away.
        ->and($saved)->toMatch('/<img alt="The chosen file"[^>]*wire:ignore[^>]*x-show="previewing && preview"/')
        ->and($saved)->toMatch('/<img src="[^"]+" alt="Photo for the publication"[^>]*x-ref="kept" x-show="! previewing"/');
});

it('fetches an address that failed again when it is given again, keeping its error rather than clearing it for nothing', function () {
    bindFakeHostResolver();
    $transport = new ScriptedImportHttpTransport([
        new ImportTransportResponse(404, ['content-type' => 'text/html'], 'gone'),
        new ImportTransportResponse(404, ['content-type' => 'text/html'], 'gone'),
    ]);
    app()->instance(ImportHttpTransport::class, $transport);
    $plan = StudioPlan::factory()->create();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageSource', 'link')
        ->set('imageUrl', 'https://example.com/photo.png')
        ->call('importImage', 'link')
        ->assertHasErrors('imageUrl');

    $page->set('imageUrl', 'https://example.com/photo.png')
        ->call('importImage', 'link')
        ->assertHasErrors('imageUrl');

    expect($transport->calls)->toHaveCount(2);
});

it('imports an image whose link names no file, an image CDN\'s, from the one link field', function () {
    configureStudioImageAnalysis();
    bindFakeHostResolver();
    // The link is no post: the page read finds no picture, so the link itself is taken as one.
    $transport = new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(400, 300)),
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(400, 300)),
    ]);
    app()->instance(ImportHttpTransport::class, $transport);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'https://cdn.example.com/image?id=42')
        ->call('importImage', 'link')
        ->assertHasNoErrors();

    expect($plan->fresh()->imageAsset)->width->toBe(400)->height->toBe(300)
        ->and(collect($transport->calls)->map(fn ($target) => $target->url)->last())->toBe('https://cdn.example.com/image?id=42');
});
