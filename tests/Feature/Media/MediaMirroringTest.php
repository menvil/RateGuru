<?php

use App\Actions\Media\DisconnectMediaStoreAction;
use App\Actions\Media\SaveMediaStoreAction;
use App\Enums\MediaStoreProvider;
use App\Enums\PostStatus;
use App\Filament\Pages\ProjectSettingsPage;
use App\Livewire\Admin\MediaStores;
use App\Models\MediaErasure;
use App\Models\MediaMirror;
use App\Models\MediaStore;
use App\Models\MediaStoreCopy;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\MediaCopyIncompleteNotification;
use App\Services\Media\MediaDisks;
use App\Services\Media\MediaEraser;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaMirroring;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaVariantWriter;
use App\Support\Media\MediaStoreDraft;
use App\Support\Settings\ProjectSettingsManager;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * The copies of the site's media (docs/architecture/media.md, "Copies"): R2 is the store the site keeps it at here,
 * Bunny and this server hold the copies.
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    Notification::fake();
    Http::fake(['*.r2.cloudflarestorage.com/*' => Http::response('', 403), '*.storage.bunnycdn.com/*' => Http::response('', 401)]);
    $this->cloud = cloudServiceInMemory();
    $this->admin = User::factory()->admin()->create();
});

function copiesAreKept(User $admin): void
{
    connectR2($admin);
    app(SaveMediaStoreAction::class)->handle($admin, MediaStoreProvider::Bunny, new MediaStoreDraft('https://de-s3.storage.bunnycdn.com', 'zone-media', 'zone-private', 'zone-media', 'zone-private', 'one', 'another'), 0);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
}

it('keeps no copy on a site that never chose a store', function () {
    connectR2($this->admin);
    uploadedPicture($this->admin);

    $this->artisan('media:mirror')->assertSuccessful();
    $this->artisan('media:mirror', ['--whole' => true])->assertSuccessful();

    expect(app(MediaDisks::class)->copies())->toBe([])
        // What is hidden or erased goes from there all the same: the files may be on their way there.
        ->and(app(MediaDisks::class)->everyPlace())->toBe([['public', 'local'], ['media-public@r2', 'media-private@r2']])
        ->and(MediaMirror::query()->count())->toBe(0)
        ->and($this->cloud->in('rg-media'))->toBe([]);
});

it('fills a new copy whole, and brings what is stored from then on', function () {
    copiesAreKept($this->admin);
    $first = uploadedPicture($this->admin);

    $this->artisan('media:mirror')->expectsOutputToContain('Bunny Storage: has every file')->assertSuccessful();
    expect($this->cloud->in('zone-media'))->toBe([$first->path])
        ->and(Storage::disk('public')->allFiles())->toBe([$first->path])
        ->and(MediaMirror::query()->pluck('complete_at')->filter())->toHaveCount(2);

    $this->travel(10)->minutes();
    $second = uploadedPicture($this->admin);
    $this->cloud->requests = [];
    $this->artisan('media:mirror')->assertSuccessful();

    expect($this->cloud->in('zone-media'))->toEqualCanonicalizing([$first->path, $second->path])
        ->and(Storage::disk('public')->allFiles())->toEqualCanonicalizing([$first->path, $second->path])
        // Neither store was listed for it.
        ->and(collect($this->cloud->requests)->filter(fn ($request): bool => str_contains($request->getUri()->getQuery(), 'list-type')))->toBeEmpty();
});

it('takes a hidden, erased or purged picture out of every copy at once', function (string $what) {
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    $this->artisan('media:mirror')->assertSuccessful();
    $post = Post::factory()->create(['image_asset_id' => $picture->id, 'status' => PostStatus::Hidden]);

    match ($what) {
        'hidden' => app(MediaLifecycleService::class)->withdraw($picture),
        'erased' => app(MediaEraser::class)->finish(DB::transaction(fn () => app(MediaEraser::class)->record($picture, null))),
        'purged' => $post->forceDelete() && $picture->delete() && app(MediaLifecycleService::class)->purge($picture, graceDays: 0),
    };

    expect($this->cloud->in('rg-media'))->toBe([])
        ->and($this->cloud->in('zone-media'))->toBe([])
        ->and(Storage::disk('public')->allFiles())->toBe([]);

    // What is hidden is kept closed at every place; of the rest nothing is.
    $this->travel(10)->minutes();
    $this->artisan('media:mirror')->assertSuccessful();
    $closed = $what === 'hidden' ? [$picture->fresh()->path] : [];
    expect($this->cloud->in('rg-private'))->toBe($closed)
        ->and($this->cloud->in('zone-private'))->toBe($closed)
        ->and(Storage::disk('local')->allFiles())->toBe($closed);
})->with(['hidden', 'erased', 'purged']);

it('closes the picture where the site serves it from though a copy does not answer, and comes back for the copy', function () {
    Exceptions::fake();
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    $this->artisan('media:mirror')->assertSuccessful();
    $this->cloud->silent = ['zone-media', 'zone-private'];

    $erasure = DB::transaction(fn () => app(MediaEraser::class)->record($picture, null));
    expect(app(MediaEraser::class)->finish($erasure))->toBeFalse()
        ->and($this->cloud->in('rg-media'))->toBe([])
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and($this->cloud->in('zone-media'))->toBe([$picture->path]);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'purge_cache') && in_array("https://media.example.com/{$picture->path}", $request['files'], true));

    $this->cloud->silent = [];
    $this->artisan('media:finish-erasures')->assertSuccessful();
    expect($this->cloud->in('zone-media'))->toBe([])
        ->and(MediaErasure::query()->sole()->finished_at)->not->toBeNull();
});

it('compares the whole once a night: brings what is missing and takes away what is left over', function () {
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    $this->artisan('media:mirror')->assertSuccessful();
    $this->travel(10)->minutes();
    $this->artisan('media:mirror')->assertSuccessful();
    unset($this->cloud->files["zone-media/{$picture->path}"]);
    $this->cloud->files['zone-media/media/post-images/left-over.jpg'] = 'x';

    $this->travel(1)->hours();
    $this->artisan('media:mirror')->assertSuccessful();
    expect($this->cloud->in('zone-media'))->toBe(['media/post-images/left-over.jpg']);

    $this->artisan('media:mirror', ['--whole' => true])->assertSuccessful();
    expect($this->cloud->in('zone-media'))->toBe([$picture->path]);
});

it('tells the administrators of a copy that has not been whole for two days, and again a week later or once it was whole', function () {
    Exceptions::fake();
    copiesAreKept($this->admin);
    uploadedPicture($this->admin);
    $this->artisan('media:mirror')->assertSuccessful();
    $this->cloud->silent = ['zone-media', 'zone-private'];

    $this->travel(1)->days();
    $this->artisan('media:mirror', ['--whole' => true])->assertSuccessful();
    Notification::assertNothingSent();

    $this->travel(2)->days();
    $this->artisan('media:mirror', ['--whole' => true])->assertSuccessful();
    $this->artisan('media:mirror')->assertSuccessful();
    Notification::assertSentToTimes($this->admin, MediaCopyIncompleteNotification::class, 1);
    Notification::assertSentTo($this->admin, MediaCopyIncompleteNotification::class, function (MediaCopyIncompleteNotification $letter): bool {
        $mail = $letter->toMail($this->admin);

        return $letter->mirror->provider === MediaStoreProvider::Bunny && str_contains($mail->subject, 'at Bunny Storage is behind') && str_contains(implode(' ', $mail->introLines), 'It last had every picture');
    });
    $this->actingAs($this->admin);
    Livewire::test(MediaStores::class)->assertSee('A copy is kept here, and is behind')->assertSee('A copy is kept here: every one of 1 files');

    $this->travel(8)->days();
    $this->artisan('media:mirror', ['--whole' => true])->assertSuccessful();
    Notification::assertSentToTimes($this->admin, MediaCopyIncompleteNotification::class, 2);

    $this->cloud->silent = [];
    $this->artisan('media:mirror', ['--whole' => true])->assertSuccessful();
    expect(MediaMirror::query()->whereNotNull('told_at')->count())->toBe(0);
});

it('forgets the copy of a store that is disconnected, or that the site moves to', function () {
    copiesAreKept($this->admin);
    $this->artisan('media:mirror')->assertSuccessful();
    expect(MediaMirror::query()->pluck('provider')->all())->toEqualCanonicalizing([MediaStoreProvider::Server, MediaStoreProvider::Bunny]);

    keepMediaAt(MediaStoreProvider::Bunny);
    $this->artisan('media:mirror')->assertSuccessful();
    expect(MediaMirror::query()->pluck('provider')->all())->toEqualCanonicalizing([MediaStoreProvider::Server, MediaStoreProvider::CloudflareR2]);
});

it('calls a copy whole that has every file but one the site itself has lost', function () {
    copiesAreKept($this->admin);
    [$kept, $lost] = [uploadedPicture($this->admin), uploadedPicture($this->admin)];
    unset($this->cloud->files["rg-media/{$lost->path}"]);

    $this->artisan('media:mirror')->assertSuccessful();

    expect($this->cloud->in('zone-media'))->toBe([$kept->path])
        ->and(MediaMirror::query()->get()->map->only('files', 'missing', 'problem')->unique()->all())->toBe([['files' => 2, 'missing' => 0, 'problem' => null]])
        ->and(MediaMirror::query()->whereNull('complete_at')->count())->toBe(0);
});

it('goes on from a listing in the next run when it had no time for everything', function () {
    copiesAreKept($this->admin);
    $files = array_map(fn () => uploadedPicture($this->admin)->path, range(1, 3));

    // One file a run at the least, however little time there is.
    foreach ([1, 2, 3] as $there) {
        MediaMirror::query()->where('provider', '!=', MediaStoreProvider::Bunny)->delete();
        app(MediaMirroring::class)->follow(collect(app(MediaMirroring::class)->mirrors())->firstWhere('provider', MediaStoreProvider::Bunny), 0);
        expect($this->cloud->in('zone-media'))->toHaveCount($there);
    }

    expect($this->cloud->in('zone-media'))->toEqualCanonicalizing($files)
        ->and(MediaMirror::query()->where('provider', MediaStoreProvider::Bunny)->sole()->followed_until)->not->toBeNull();

    // So much changed since that the time is not enough to ask for each: a listing next.
    app(MediaMirroring::class)->follow(MediaMirror::query()->where('provider', MediaStoreProvider::Bunny)->sole(), 0);
    expect(MediaMirror::query()->where('provider', MediaStoreProvider::Bunny)->sole()->followed_until)->toBeNull();
});

it('counts a copy anew once its place is another, and not when its keys are', function () {
    copiesAreKept($this->admin);
    $this->cloud->buckets[] = 'zone-other';
    uploadedPicture($this->admin);
    $this->artisan('media:mirror')->assertSuccessful();
    $save = fn (string $public, string $secret) => app(SaveMediaStoreAction::class)->handle($this->admin, MediaStoreProvider::Bunny, new MediaStoreDraft('https://de-s3.storage.bunnycdn.com', $public, 'zone-private', $public, 'zone-private', $secret, 'another'), MediaStore::query()->where('provider', MediaStoreProvider::Bunny)->sole()->lock_version);

    $save('zone-media', 'a new secret');
    expect(MediaMirror::query()->where('provider', MediaStoreProvider::Bunny)->exists())->toBeTrue();

    $save('zone-other', 'a new secret');
    expect(MediaMirror::query()->where('provider', MediaStoreProvider::Bunny)->exists())->toBeFalse();
    $this->artisan('media:mirror')->assertSuccessful();
    expect($this->cloud->in('zone-other'))->toHaveCount(1);

    app(DisconnectMediaStoreAction::class)->handle($this->admin, MediaStoreProvider::Bunny);
    expect(MediaMirror::query()->pluck('provider')->all())->toBe([MediaStoreProvider::Server]);
});

it('asks a copy that does not answer once, not once a file, and hides the picture everywhere else', function () {
    Exceptions::fake();
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    app(MediaVariantWriter::class)->write($picture, $this->cloud->files["rg-media/{$picture->path}"], variantSpec());
    $this->artisan('media:mirror')->assertSuccessful();
    Post::factory()->create(['image_asset_id' => $picture->id, 'status' => PostStatus::Hidden]);
    $this->cloud->silent = ['zone-media', 'zone-private'];
    $this->cloud->requests = [];

    expect(app(MediaLifecycleService::class)->withdraw($picture))->toBeFalse()
        ->and($this->cloud->in('rg-media'))->toBe([])
        ->and($this->cloud->in('rg-private'))->toHaveCount(2)
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(collect($this->cloud->requests)->filter(fn ($request): bool => str_contains((string) $request->getUri(), '/zone-'))->count())->toBe(1);
});

it('drops a size made again from the copies as well', function () {
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    $bytes = $this->cloud->files["rg-media/{$picture->path}"];
    $variant = app(MediaVariantWriter::class)->write($picture, $bytes, variantSpec());
    $this->artisan('media:mirror')->assertSuccessful();
    expect($this->cloud->in('zone-media'))->toContain($variant->path);

    $again = app(MediaVariantWriter::class)->write($picture, $bytes, variantSpec(quality: 20));

    expect($again->path)->not->toBe($variant->path)
        ->and($this->cloud->in('zone-media'))->not->toContain($variant->path)
        ->and(Storage::disk('public')->exists($variant->path))->toBeFalse();
});

it('leaves a copy another run is at to that run', function () {
    copiesAreKept($this->admin);
    uploadedPicture($this->admin);
    Cache::store('database')->getStore()->lock('media-mirror:bunny', 60)->get();

    $this->artisan('media:mirror')->expectsOutputToContain('Bunny Storage: another run is at it.')->assertSuccessful();

    expect($this->cloud->in('zone-media'))->toBe([])
        ->and(Storage::disk('public')->allFiles())->toHaveCount(1);
});

it('has Cloudflare forget what went, though something else of the picture would not', function () {
    Exceptions::fake();
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    app(MediaVariantWriter::class)->write($picture, $this->cloud->files["rg-media/{$picture->path}"], variantSpec());
    Post::factory()->create(['image_asset_id' => $picture->id, 'status' => PostStatus::Hidden]);
    // The picture's own file is deleted, and its directory can no longer be listed.
    $this->cloud->onDelete = function (string $key) use ($picture): void {
        $key === "rg-media/{$picture->path}" && $this->cloud->silent = ['rg-media'];
    };

    expect(app(MediaLifecycleService::class)->withdraw($picture))->toBeFalse();
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'purge_cache') && in_array("https://media.example.com/{$picture->path}", $request['files'], true));
});

it('puts a picture back with all its files, or not yet while a copy that may have one does not answer', function () {
    Exceptions::fake();
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    $post = Post::factory()->create(['image_asset_id' => $picture->id, 'status' => PostStatus::Hidden]);
    $media = app(MediaLifecycleService::class);
    $media->withdraw($picture);
    $this->artisan('media:mirror')->assertSuccessful();
    $hidden = $picture->fresh()->path;
    // The site's own store and this server have lost it: Bunny alone has it.
    unset($this->cloud->files["rg-private/{$hidden}"]);
    Storage::disk('local')->delete($hidden);
    $post->update(['status' => PostStatus::Published]);

    $this->cloud->silent = ['zone-media', 'zone-private'];
    expect(fn () => $media->reinstate($picture))->toThrow(Exception::class)
        ->and($picture->fresh()->path)->toBe($hidden);

    $this->cloud->silent = [];
    expect($media->reinstate($picture))->toBeTrue()
        ->and($this->cloud->in('rg-media'))->toBe([$picture->path]);
});

it('waits with a file only a silent copy may have, and hides the rest of the picture meanwhile', function () {
    Exceptions::fake();
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    $size = app(MediaVariantWriter::class)->write($picture, $this->cloud->files["rg-media/{$picture->path}"], variantSpec());
    $this->artisan('media:mirror')->assertSuccessful();
    Post::factory()->create(['image_asset_id' => $picture->id, 'status' => PostStatus::Hidden]);
    // The site's own store and this server have lost the size: Bunny alone has it.
    $bytes = $this->cloud->files["zone-media/{$size->path}"];
    unset($this->cloud->files["rg-media/{$size->path}"]);
    Storage::disk('public')->delete($size->path);
    $this->cloud->silent = ['zone-media', 'zone-private'];
    $this->cloud->onDelete = fn () => $this->cloud->silent = [];

    expect(app(MediaLifecycleService::class)->withdraw($picture))->toBeFalse()
        ->and($this->cloud->in('rg-media'))->toBe([])
        ->and($this->cloud->in('rg-private'))->toHaveCount(1)
        // It answered again a moment later, and still has what nobody else does.
        ->and($this->cloud->files["zone-media/{$size->path}"])->toBe($bytes)
        ->and($size->fresh()->path)->toBe($size->path);

    expect(app(MediaLifecycleService::class)->withdraw($picture->fresh()))->toBeTrue()
        ->and($this->cloud->files['rg-private/'.$size->fresh()->path])->toBe($bytes)
        ->and($this->cloud->in('zone-media'))->toBe([]);
});

it('opens again a size hidden without its picture, once the post is back', function () {
    Exceptions::fake();
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    $size = app(MediaVariantWriter::class)->write($picture, $this->cloud->files["rg-media/{$picture->path}"], variantSpec());
    $post = Post::factory()->create(['image_asset_id' => $picture->id, 'status' => PostStatus::Hidden]);
    // The picture itself is lost, unless Bunny has it.
    unset($this->cloud->files["rg-media/{$picture->path}"]);
    $this->cloud->silent = ['zone-media', 'zone-private'];
    expect(app(MediaLifecycleService::class)->withdraw($picture))->toBeFalse()
        ->and([$picture->fresh()->disk, $size->fresh()->disk])->toBe(['media-public', 'media-private']);

    $this->cloud->silent = [];
    expect(app(MediaLifecycleService::class)->reinstate($picture->fresh()))->toBeFalse();
    $post->update(['status' => PostStatus::Published]);

    expect(app(MediaLifecycleService::class)->reinstate($picture->fresh()))->toBeTrue()
        ->and($size->fresh()->only('disk', 'path'))->toBe(['disk' => 'media-public', 'path' => $size->path])
        ->and($this->cloud->in('rg-media'))->toBe([$size->path])
        ->and($this->cloud->in('rg-private'))->toBe([]);
});

it('goes on in minutes with a file the store would not take, though it is an old one', function () {
    copiesAreKept($this->admin);
    $old = uploadedPicture($this->admin);
    $this->travel(3)->days();
    $this->cloud->onPut = fn (string $key): ?PromiseInterface => str_starts_with($key, 'zone-') ? $this->cloud->refused(503, 'SlowDown') : null;

    $this->artisan('media:mirror')->assertSuccessful();
    $bunny = MediaMirror::query()->where('provider', MediaStoreProvider::Bunny)->sole();
    expect($bunny->missing)->toBe(1)->and($bunny->problem)->toContain($old->path);

    $this->cloud->onPut = null;
    $this->travel(5)->minutes();
    $this->artisan('media:mirror')->assertSuccessful();
    expect($this->cloud->in('zone-media'))->toBe([$old->path])
        ->and($bunny->fresh()->only('missing', 'problem'))->toBe(['missing' => 0, 'problem' => null]);
});

it('calls no copy whole that has another file under a picture’s name, and goes on saying so', function () {
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    $this->cloud->files["zone-media/{$picture->path}"] = 'another file';

    foreach (['--whole' => true, '--seconds' => 5] as $option => $value) {
        $this->artisan('media:mirror', [$option => $value])->assertSuccessful();
        $bunny = MediaMirror::query()->where('provider', MediaStoreProvider::Bunny)->sole();

        expect($bunny->complete_at)->toBeNull()
            ->and($bunny->missing)->toBe(1)
            ->and($bunny->problem)->toContain('There is another file at the store under this name');
    }
});

it('goes on without the last uploads when the store that has them does not answer, and only once told', function () {
    Exceptions::fake();
    copiesAreKept($this->admin);
    $copied = uploadedPicture($this->admin);
    $this->artisan('media:mirror')->assertSuccessful();
    // Stored a moment before R2 went.
    $lost = uploadedPicture($this->admin);
    Http::fake(['media.example.com/*' => function ($request) {
        $file = $this->cloud->files['zone-media'.parse_url($request->url(), PHP_URL_PATH)] ?? null;

        return Http::response($file ?? '', $file === null ? 404 : 200, ['Access-Control-Allow-Origin' => '*']);
    }]);
    $this->actingAs($this->admin);

    // While it answers they are to be copied, and there is nothing to go without.
    Livewire::test(MediaStores::class)->call('askToChoose', 'bunny')->call('choose')
        ->assertSee('1 of the site’s 2 files aren’t at Bunny Storage yet. Copy them there first.')
        ->assertSet('without', null);

    $this->cloud->silent = ['rg-media', 'rg-private'];
    $dialog = Livewire::test(MediaStores::class)->call('askToChoose', 'bunny')->call('choose')
        ->assertSee('One file isn’t at Bunny Storage, and Cloudflare R2 doesn’t give it now.')
        ->assertSee('Keep media there without that file');
    expect(app(ProjectSettingsManager::class)->current()->mediaStore())->toBe(MediaStoreProvider::CloudflareR2);

    $dialog->call('choose')->assertSet('problem', null)->assertDispatched('rg-admin-toast', tone: 'success');
    app(ProjectSettingsManager::class)->flush();
    expect(app(ProjectSettingsManager::class)->current()->mediaStore())->toBe(MediaStoreProvider::Bunny)
        ->and($this->cloud->in('zone-media'))->toBe([$copied->path]);

    // R2 answers again: the button brings it.
    $this->cloud->silent = [];
    MediaStoreCopy::query()->update(['finished_at' => now()]);
    Livewire::test(MediaStores::class)->assertSee('Copy the rest')->call('copyTo', 'bunny');
    expect($this->cloud->in('zone-media'))->toEqualCanonicalizing([$copied->path, $lost->path]);
});

it('takes no new address that leads to a copy, whose pictures are the same, and not to the store', function () {
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    $this->artisan('media:mirror')->assertSuccessful();
    keepMediaAt(MediaStoreProvider::Bunny);
    $leads = 'the server';
    Http::fake(['pictures.example.com/*' => function ($request) use (&$leads) {
        $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
        $file = $leads === 'the server' ? Storage::disk('public')->get($path) : $this->cloud->files["zone-media/{$path}"] ?? null;

        return Http::response($file ?? '', $file === null ? 404 : 200, ['Content-Type' => 'image/jpeg', 'Access-Control-Allow-Origin' => '*']);
    }]);
    $this->actingAs($this->admin);
    $save = fn () => Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])->set('data.media_url', 'https://pictures.example.com')->dispatch('save-project-settings');

    $save()->assertHasErrors(['data.media_url'])->assertSee('https://pictures.example.com doesn’t lead to Bunny Storage');

    $leads = 'Bunny';
    $save()->assertHasNoErrors();
    expect(ProjectSettings::query()->sole()->media_url)->toBe('https://pictures.example.com')
        ->and($this->cloud->in('zone-media'))->toBe([$picture->path]);
});

it('goes back to this server, or on to another store, while the one it is at does not answer at all', function (MediaStoreProvider $next, string $public) {
    Exceptions::fake();
    copiesAreKept($this->admin);
    $picture = uploadedPicture($this->admin);
    $this->artisan('media:mirror')->assertSuccessful();
    // R2 closed the account, and the media address was pointed at the next place.
    $this->cloud->silent = ['rg-media', 'rg-private'];
    Http::fake(['media.example.com/*' => function ($request) use ($next, $public) {
        $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
        $file = $next === MediaStoreProvider::Server ? Storage::disk('public')->get($path) : $this->cloud->files["{$public}/{$path}"] ?? null;

        return Http::response($file ?? '', $file === null ? 404 : 200, ['Access-Control-Allow-Origin' => '*']);
    }]);
    $this->actingAs($this->admin);

    Livewire::test(MediaStores::class)
        ->call('askToChoose', $next->value)
        ->call('choose')
        ->assertSet('problem', null)
        ->assertDispatched('rg-admin-toast', tone: 'success');

    expect(app(ProjectSettingsManager::class)->current()->mediaStore())->toBe($next)
        ->and(app(MediaStorage::class)->exists(new MediaLocation($picture->fresh()->disk, $picture->path)))->toBeTrue();

    // The site lives on: a picture comes in, and one is hidden.
    $new = uploadedPicture($this->admin);
    Post::factory()->create(['image_asset_id' => $picture->id, 'status' => PostStatus::Hidden]);
    app(MediaLifecycleService::class)->withdraw($picture);
    $open = $next === MediaStoreProvider::Server ? Storage::disk('public')->allFiles() : $this->cloud->in($public);
    expect($open)->toBe([$new->path]);
})->with([
    'this server' => [MediaStoreProvider::Server, ''],
    'Bunny' => [MediaStoreProvider::Bunny, 'zone-media'],
]);
