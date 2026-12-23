<?php

use App\Actions\Media\DisconnectMediaStoreAction;
use App\Actions\Media\SaveMediaStoreAction;
use App\Enums\MediaKind;
use App\Enums\MediaStoreProvider;
use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Enums\PostStatus;
use App\Exceptions\Media\CannotManageMediaStoreException;
use App\Livewire\Admin\MediaStores;
use App\Models\MediaAsset;
use App\Models\MediaStore;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\MediaDisks;
use App\Services\Media\MediaEraser;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaOrphanScanner;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaStoreDisks;
use App\Services\Media\MediaStoreRequest;
use App\Services\Media\MediaUrlResolver;
use App\Services\Media\MediaVariantGenerator;
use App\Services\Media\MediaVariantWriter;
use App\Support\Media\ImageUploadStorer;
use App\Support\Media\MediaAssetCreator;
use App\Support\Media\MediaStoreDraft;
use App\Support\Media\PostImagePresenter;
use App\Support\Settings\ProjectSettingsManager;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Psr\Http\Message\RequestInterface;

/*
 * Keeping the site's media at a cloud service (docs/architecture/media.md, "Stores"): connecting one, and what the
 * site does once it keeps its media there — and that none of it is noticed while it does not.
 */

const R2_ENDPOINT = 'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com';

/** A cloud service in memory, answering what the S3 driver asks of it. */
final class S3InMemory
{
    /** @var array<string, string> "bucket/path" => contents */
    public array $files = [];

    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<string> */
    public array $buckets = ['rg-media', 'rg-private', 'zone-media', 'zone-private'];

    /** @var array{int, string}|null the status and the code every request is refused with */
    public ?array $refusal = null;

    public bool $isDown = false;

    /** How many bytes of a file a download gives before it breaks off, the whole length announced; null for all of it. */
    public ?int $cutAt = null;

    /** Asked before a file is stored; what it returns is the answer, unless null. */
    public ?Closure $onPut = null;

    /** @param  array<string, mixed>  $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $this->requests[] = $request;

        if ($this->isDown) {
            return Create::rejectionFor(['exception' => new RuntimeException('Could not resolve host'), 'connection_error' => true, 'response' => null]);
        }

        [$bucket, $path] = explode('/', ltrim(rawurldecode($request->getUri()->getPath()), '/'), 2) + [1 => ''];
        $key = "{$bucket}/{$path}";

        return match (true) {
            $this->refusal !== null => $this->refused(...$this->refusal),
            ! in_array($bucket, $this->buckets, true) => $this->refused(404, 'NoSuchBucket'),
            $request->getMethod() === 'PUT' => ($this->onPut === null ? null : ($this->onPut)($key)) ?? $this->stored($key, (string) $request->getBody()),
            $request->getMethod() === 'DELETE' => $this->deleted($key),
            $path === '' => $this->listed($bucket, $request->getUri()->getQuery()),
            ! isset($this->files[$key]) => $this->refused(404, 'NoSuchKey'),
            default => Create::promiseFor(new Response(200, ['Content-Length' => (string) strlen($this->files[$key]), 'Last-Modified' => 'Mon, 01 Jun 2026 10:00:00 GMT'], $request->getMethod() === 'HEAD' ? '' : substr($this->files[$key], 0, $this->cutAt))),
        };
    }

    /** @return list<string> */
    public function in(string $bucket): array
    {
        return array_values(array_map(fn (string $key): string => substr($key, strlen($bucket) + 1), array_filter(array_keys($this->files), fn (string $key): bool => str_starts_with($key, "{$bucket}/"))));
    }

    private function stored(string $key, string $contents): PromiseInterface
    {
        $this->files[$key] = $contents;

        return Create::promiseFor(new Response(200));
    }

    private function deleted(string $key): PromiseInterface
    {
        unset($this->files[$key]);

        return Create::promiseFor(new Response(204));
    }

    private function listed(string $bucket, string $query): PromiseInterface
    {
        parse_str($query, $asked);
        $found = array_filter($this->in($bucket), fn (string $path): bool => str_starts_with($path, (string) ($asked['prefix'] ?? '')));
        $xml = implode('', array_map(fn (string $path): string => "<Contents><Key>{$path}</Key><LastModified>2026-06-01T10:00:00.000Z</LastModified><Size>1</Size></Contents>", $found));

        return Create::promiseFor(new Response(200, [], "<?xml version=\"1.0\"?><ListBucketResult><IsTruncated>false</IsTruncated>{$xml}</ListBucketResult>"));
    }

    private function refused(int $status, string $code): PromiseInterface
    {
        return Create::rejectionFor([
            'exception' => new RuntimeException("HTTP {$status}"),
            'connection_error' => false,
            'response' => new Response($status, [], "<?xml version=\"1.0\"?><Error><Code>{$code}</Code><Message>No.</Message></Error>"),
        ]);
    }
}

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    // Asked without a key, a service gives nothing.
    Http::fake(['*.r2.cloudflarestorage.com/*' => fn () => Http::response('', $this->opensToAnybody ? 200 : 403), '*.bunnycdn.com/*' => Http::response('', 401)]);
    $this->opensToAnybody = false;
    $this->cloud = $cloud = new S3InMemory;
    app()->instance(MediaStoreDisks::class, new class(app(FilesystemManager::class), $cloud) extends MediaStoreDisks
    {
        public function __construct(FilesystemManager $filesystem, private readonly S3InMemory $cloud)
        {
            parent::__construct($filesystem);
        }

        public function open(MediaStore $store, MediaVisibility $visibility, array $options = []): FilesystemAdapter
        {
            return parent::open($store, $visibility, [...$options, 'http_handler' => $this->cloud]);
        }
    });
    $this->admin = User::factory()->admin()->create();
});

function r2Draft(string ...$changes): MediaStoreDraft
{
    return new MediaStoreDraft(...['endpoint' => R2_ENDPOINT, 'publicBucket' => 'rg-media', 'privateBucket' => 'rg-private', 'publicKey' => 'key-id', 'privateKey' => 'key-id', 'publicSecret' => 'the-secret', 'privateSecret' => 'the-secret', ...$changes]);
}

function connectR2(User $admin): MediaStore
{
    return app(SaveMediaStoreAction::class)->handle($admin, MediaStoreProvider::CloudflareR2, r2Draft(), 0);
}

/** The site keeps its media there from now on, as the next request finds it. */
function keepMediaAt(?MediaStoreProvider $provider): void
{
    app(ProjectSettingsManager::class)->lockedRow()->forceFill(['media_store' => $provider?->value, 'media_url' => 'https://media.example.com'])->save();
    app(ProjectSettingsManager::class)->flush();
}

function uploadedPicture(User $owner): MediaAsset
{
    $stored = app(ImageUploadStorer::class)->store(UploadedFile::fake()->image('cat.jpg', 900, 700), MediaStoreRequest::forPostImage($owner->id));

    return app(MediaAssetCreator::class)->create($stored, MediaKind::PostImage, $owner);
}

it('keeps everything on this server’s own disks, under their own names, while no store was ever chosen', function () {
    connectR2($this->admin);
    $this->cloud->requests = [];
    $disks = app(MediaDisks::class);

    $asset = uploadedPicture($this->admin);

    expect([$disks->public(), $disks->private()])->toBe(['public', 'local'])
        ->and($disks->places(MediaVisibility::Public))->toBe(['public'])
        ->and($asset->disk)->toBe('public')
        ->and(Storage::disk('public')->exists($asset->path))->toBeTrue()
        ->and(app(MediaUrlResolver::class)->publicUrl(new MediaLocation($asset->disk, $asset->path), $asset->visibility))->toContain('/storage/'.$asset->path)
        // Not a word to the service.
        ->and($this->cloud->requests)->toBe([]);
});

it('takes an endpoint of the service alone, and signs for the region in it', function (MediaStoreProvider $provider, string $typed, ?string $endpoint, string $region = '') {
    expect($provider->endpoint($typed))->toBe($endpoint);
    $endpoint === null || expect($provider->region($endpoint))->toBe($region);
})->with([
    'R2, as its panel gives it, a bucket after it' => [MediaStoreProvider::CloudflareR2, R2_ENDPOINT.'/rg-media', R2_ENDPOINT, 'auto'],
    'R2 in the EU' => [MediaStoreProvider::CloudflareR2, 'https://0123456789abcdef0123456789abcdef.eu.r2.cloudflarestorage.com', 'https://0123456789abcdef0123456789abcdef.eu.r2.cloudflarestorage.com', 'auto'],
    'Bunny' => [MediaStoreProvider::Bunny, ' https://DE-s3.storage.bunnycdn.com/ ', 'https://de-s3.storage.bunnycdn.com', 'de'],
    'Backblaze' => [MediaStoreProvider::BackblazeB2, 'https://s3.eu-central-003.backblazeb2.com', 'https://s3.eu-central-003.backblazeb2.com', 'eu-central-003'],
    'another service’s' => [MediaStoreProvider::Bunny, R2_ENDPOINT, null],
    'without TLS' => [MediaStoreProvider::BackblazeB2, 'http://s3.eu-central-003.backblazeb2.com', null],
    'this host behind a name that ends like the service’s' => [MediaStoreProvider::BackblazeB2, 'https://localhost/?s3.eu-central-003.backblazeb2.com', null],
    'a host that only begins like it' => [MediaStoreProvider::BackblazeB2, 'https://s3.eu-central-003.backblazeb2.com.example.com', null],
    'with a port' => [MediaStoreProvider::BackblazeB2, 'https://s3.eu-central-003.backblazeb2.com:8443', null],
]);

it('connects a service once a file was written, read and deleted in both places, and keeps its keys encrypted', function () {
    $store = connectR2($this->admin);

    $asked = array_map(fn (RequestInterface $request): string => $request->getMethod().' '.explode('/', $request->getUri()->getPath())[1], $this->cloud->requests);
    $kept = (string) DB::table('media_stores')->value('credentials');

    expect($asked)->toContain('PUT rg-media', 'GET rg-media', 'DELETE rg-media', 'PUT rg-private', 'GET rg-private', 'DELETE rg-private')
        ->and($this->cloud->files)->toBe([])
        ->and($store->fresh()->credentials['public'])->toBe(['key' => 'key-id', 'secret' => 'the-secret'])
        ->and($kept)->not->toContain('the-secret')->not->toContain('key-id')
        ->and(json_encode($store->fresh()))->not->toContain('the-secret')
        ->and($store->updated_by_user_id)->toBe($this->admin->id)
        ->and(app(MediaDisks::class)->public())->toBe('public');
});

it('says what is wrong with a service that does not work, and keeps nothing of it', function (Closure $given, string $said) {
    $given($this->cloud);

    expect(fn () => connectR2($this->admin))->toThrow(CannotManageMediaStoreException::class, $said)
        ->and(MediaStore::query()->count())->toBe(0);
})->with([
    'a key it does not know' => [fn (S3InMemory $cloud) => $cloud->refusal = [403, 'InvalidAccessKeyId'], 'Cloudflare R2, bucket “rg-media”: it does not know this key.'],
    'another key’s secret' => [fn (S3InMemory $cloud) => $cloud->refusal = [403, 'SignatureDoesNotMatch'], 'the secret is not this key’s.'],
    'a key that may not write' => [fn (S3InMemory $cloud) => $cloud->refusal = [403, 'AccessDenied'], 'the key may not write a file there.'],
    'a closed bucket nobody made' => [fn (S3InMemory $cloud) => $cloud->buckets = ['rg-media'], 'bucket “rg-private”: there is no such place in this account.'],
    'nothing at the endpoint' => [fn (S3InMemory $cloud) => $cloud->isDown = true, 'nothing answers at its endpoint.'],
]);

it('refuses a closed place anybody can open, and asks for its file there without a key', function () {
    $this->opensToAnybody = true;

    expect(fn () => connectR2($this->admin))->toThrow(CannotManageMediaStoreException::class, 'bucket “rg-private”: anybody can open its files without a key.')
        ->and(MediaStore::query()->count())->toBe(0)
        ->and($this->cloud->files)->toBe([]);
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), R2_ENDPOINT.'/rg-private/connection-check/') && ! $request->hasHeader('Authorization'));
});

it('lets nobody but an administrator connect or disconnect one, and asks the service nothing for them', function () {
    $moderator = User::factory()->moderator()->create();

    expect(fn () => connectR2($moderator))->toThrow(CannotManageMediaStoreException::class, 'can’t change')
        ->and($this->cloud->requests)->toBe([]);

    connectR2($this->admin);
    expect(fn () => app(DisconnectMediaStoreAction::class)->handle($moderator, MediaStoreProvider::CloudflareR2))->toThrow(CannotManageMediaStoreException::class)
        ->and(MediaStore::query()->count())->toBe(1);
    $this->actingAs($moderator);
    Livewire::test(MediaStores::class)->assertForbidden();
});

it('refuses a draft drawn from what somebody has changed since', function () {
    connectR2($this->admin);

    expect(fn () => connectR2($this->admin))->toThrow(CannotManageMediaStoreException::class, 'Someone else changed this service');

    // Disconnected and connected again since: still another's, not the one the draft was drawn from.
    $drawn = MediaStore::query()->sole()->lock_version;
    app(DisconnectMediaStoreAction::class)->handle($this->admin, MediaStoreProvider::CloudflareR2);
    $this->travel(1)->minutes();
    connectR2($this->admin);
    expect(fn () => app(SaveMediaStoreAction::class)->handle($this->admin, MediaStoreProvider::CloudflareR2, r2Draft(publicKey: 'old'), $drawn))->toThrow(CannotManageMediaStoreException::class, 'Someone else changed this service');
});

it('lets only the keys change where the media is, and does not let go of it', function () {
    $version = connectR2($this->admin)->lock_version;
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $save = app(SaveMediaStoreAction::class);

    expect(fn () => $save->handle($this->admin, MediaStoreProvider::CloudflareR2, r2Draft(publicBucket: 'zone-media'), $version))->toThrow(CannotManageMediaStoreException::class, 'keeps its pictures and video at Cloudflare R2')
        ->and(fn () => app(DisconnectMediaStoreAction::class)->handle($this->admin, MediaStoreProvider::CloudflareR2))->toThrow(CannotManageMediaStoreException::class);

    $save->handle($this->admin, MediaStoreProvider::CloudflareR2, r2Draft(publicKey: 'new-key', privateKey: 'new-key', publicSecret: 'new-secret'), $version);
    expect(MediaStore::query()->sole()->credentials['private'])->toBe(['key' => 'new-key', 'secret' => 'new-secret']);
});

it('puts a new picture and its sizes at the store, gives them the media address, and asks for no access list', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $this->cloud->requests = [];

    $asset = uploadedPicture($this->admin);
    $variant = app(MediaVariantWriter::class)->write($asset, $this->cloud->files["rg-media/{$asset->path}"], variantSpec());

    expect([$asset->disk, $variant->disk])->toBe(['media-public', 'media-public'])
        ->and($this->cloud->in('rg-media'))->toBe([$asset->path, $variant->path])
        ->and([...Storage::disk('public')->allFiles(), ...Storage::disk('local')->allFiles()])->toBe([])
        ->and(app(MediaUrlResolver::class)->publicUrl(new MediaLocation($asset->disk, $asset->path), $asset->visibility))->toBe('https://media.example.com/'.$asset->path);

    $put = collect($this->cloud->requests)->first(fn (RequestInterface $request): bool => $request->getMethod() === 'PUT');
    expect($put->hasHeader('x-amz-acl'))->toBeFalse()
        ->and($put->getHeaderLine('Authorization'))->not->toContain('x-amz-acl')
        ->and($put->getHeaderLine('Content-Type'))->toBe('image/jpeg')
        ->and($put->getHeaderLine('Cache-Control'))->toBe('public, max-age=604800')
        ->and($put->getHeaderLine('Host'))->toBe((string) parse_url(R2_ENDPOINT, PHP_URL_HOST));
});

it('takes a hidden post’s picture to the closed place of the same store, shows it to moderators by a signed link, and brings it back', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $asset = uploadedPicture($this->admin);
    $path = $asset->path;
    $post = Post::factory()->create(['image_asset_id' => $asset->id, 'status' => PostStatus::Hidden]);

    expect(app(MediaLifecycleService::class)->withdraw($asset))->toBeTrue()
        ->and($asset->refresh()->disk)->toBe('media-private')
        ->and($this->cloud->in('rg-media'))->toBe([])
        ->and($this->cloud->in('rg-private'))->toBe([$asset->path]);

    $shown = $this->actingAs(User::factory()->moderator()->create())->get(route('moderation.withdrawn-media', ['path' => $asset->path]));
    $link = (string) $shown->assertRedirect()->headers->get('Location');
    expect($link)->toStartWith(R2_ENDPOINT.'/rg-private/'.$asset->path)->toContain('X-Amz-Signature=')->toContain('X-Amz-Expires=1800')
        ->and($shown->headers->get('Cache-Control'))->toContain('no-store');
    $this->actingAs(User::factory()->create())->get(route('moderation.withdrawn-media', ['path' => $asset->path]))->assertForbidden();

    $post->update(['status' => PostStatus::Published]);
    expect(app(MediaLifecycleService::class)->reinstate($asset))->toBeTrue()
        ->and([$asset->refresh()->disk, $asset->path])->toBe(['media-public', $path])
        ->and($this->cloud->in('rg-private'))->toBe([]);
});

it('leaves a picture where it is when its download breaks off, and makes nothing of a part of it', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $asset = uploadedPicture($this->admin);
    $before = $this->cloud->files;
    Post::factory()->create(['image_asset_id' => $asset->id, 'status' => PostStatus::Hidden]);
    $this->cloud->cutAt = 300;

    expect(fn () => app(MediaLifecycleService::class)->withdraw($asset))->toThrow(MediaStorageException::class)
        ->and(fn () => app(MediaVariantGenerator::class)->generateAll($asset))->toThrow(MediaStorageException::class)
        ->and($this->cloud->files)->toBe($before)
        ->and($asset->fresh()->disk)->toBe('media-public');
});

it('takes back nothing another move is in the middle of, once its own took longer than its lock', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $asset = uploadedPicture($this->admin);
    $contents = $this->cloud->files["rg-media/{$asset->path}"];
    Post::factory()->create(['image_asset_id' => $asset->id, 'status' => PostStatus::Hidden]);
    $hidden = "rg-private/media/withdrawn/{$asset->path}";
    $second = null;
    // The first move stalls past its lock; the second takes it and has stored the same copy, its rows still to follow.
    $this->cloud->onPut = function (string $key) use ($asset, $contents, $hidden, &$second): ?PromiseInterface {
        $this->cloud->onPut = null;
        $this->travel(1)->hours();
        $second = MediaLifecycleService::assetFilesLock($asset->id);
        expect($second->get())->toBeTrue();
        $this->cloud->files[$hidden] = $contents;

        return null;
    };

    expect(fn () => app(MediaLifecycleService::class)->withdraw($asset))->toThrow(RuntimeException::class, 'took longer than its lock')
        ->and($this->cloud->files)->toHaveKey($hidden);
    $second->release();
});

it('takes back nothing another move has finished once its own took longer than its lock', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $asset = uploadedPicture($this->admin);
    $variant = app(MediaVariantWriter::class)->write($asset, $this->cloud->files["rg-media/{$asset->path}"], variantSpec());
    Post::factory()->create(['image_asset_id' => $asset->id, 'status' => PostStatus::Hidden]);
    $media = app(MediaLifecycleService::class);
    // The first move stalls on the size, which the master has gone before; the second does it all; then the first goes on.
    $this->cloud->onPut = function (string $key) use ($media, $asset, $variant): ?PromiseInterface {
        if (! str_ends_with($key, basename($variant->path))) {
            return null;
        }

        $this->cloud->onPut = null;
        $this->travel(1)->hours();
        expect($media->withdraw($asset->fresh()))->toBeTrue();

        return Create::rejectionFor(['exception' => new RuntimeException('timed out'), 'connection_error' => true, 'response' => null]);
    };

    expect(fn () => $media->withdraw($asset))->toThrow(RuntimeException::class, 'took longer than its lock')
        ->and($this->cloud->in('rg-media'))->toBe([])
        ->and($this->cloud->in('rg-private'))->toEqualCanonicalizing([$asset->refresh()->path, $variant->refresh()->path])
        ->and([$asset->disk, $variant->disk])->toBe(['media-private', 'media-private']);
});

it('knows a file of this server by either of its names, and never deletes the one it has just written', function () {
    $asset = uploadedPicture($this->admin);
    $bytes = (string) Storage::disk('public')->get($asset->path);
    $variant = app(MediaVariantWriter::class)->write($asset, $bytes, variantSpec());
    // The site names its disks by the store from now on, and the picture's size is made again.
    keepMediaAt(MediaStoreProvider::Server);
    $asset->update(['disk' => 'media-public']);

    $again = app(MediaVariantWriter::class)->write($asset, $bytes, variantSpec());

    expect([$again->disk, $again->path])->toBe(['media-public', $variant->path])
        ->and(Storage::disk('public')->exists($again->path))->toBeTrue();
});

it('takes a store at its word that a picture is there when a post is shared, and still asks this server’s disk', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $asset = uploadedPicture($this->admin);
    $this->cloud->requests = [];

    expect(app(PostImagePresenter::class)->openGraphAsset($asset->load('variants'))?->url)->toBe('https://media.example.com/'.$asset->path)
        ->and($this->cloud->requests)->toBe([]);

    $lost = MediaAsset::factory()->postImage()->create(['path' => 'media/post-images/lost.jpg']);
    expect(app(PostImagePresenter::class)->openGraphAsset($lost->load('variants')))->toBeNull();
});

it('moves between stores without touching a row', function () {
    connectR2($this->admin);
    app(SaveMediaStoreAction::class)->handle($this->admin, MediaStoreProvider::Bunny, new MediaStoreDraft('https://de-s3.storage.bunnycdn.com', 'zone-media', 'zone-private', 'zone-media', 'zone-private', 'one', 'another'), 0);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $asset = uploadedPicture($this->admin);
    $location = new MediaLocation($asset->disk, $asset->path);
    $bytes = $this->cloud->files["rg-media/{$asset->path}"];
    $storage = app(MediaStorage::class);
    // The same file under the same name wherever a copy of it is kept.
    $this->cloud->files["zone-media/{$asset->path}"] = $bytes;
    Storage::disk('public')->put($asset->path, $bytes);

    $this->cloud->requests = [];
    keepMediaAt(MediaStoreProvider::Bunny);
    expect($storage->exists($location))->toBeTrue()
        ->and((string) end($this->cloud->requests)->getUri())->toBe("https://de-s3.storage.bunnycdn.com/zone-media/{$asset->path}")
        // Each zone is reached by its own name and password.
        ->and(end($this->cloud->requests)->getHeaderLine('Authorization'))->toContain('Credential=zone-media/');

    $this->cloud->requests = [];
    keepMediaAt(MediaStoreProvider::Server);
    expect($storage->exists($location))->toBeTrue()
        ->and(uploadedPicture($this->admin)->disk)->toBe('media-public')
        ->and($this->cloud->requests)->toBe([])
        ->and($asset->fresh()->only('disk', 'path'))->toBe($asset->only('disk', 'path'));
});

it('takes no file for an orphan that a row names at another place, and finds the ones no row names at each', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $asset = uploadedPicture($this->admin);
    Storage::disk('public')->put($asset->path, 'the copy it left here');
    Storage::disk('public')->put('media/post-images/nobodys.jpg', 'x');
    touch(Storage::disk('public')->path('media/post-images/nobodys.jpg'), now()->subYear()->getTimestamp());
    touch(Storage::disk('public')->path($asset->path), now()->subYear()->getTimestamp());
    $this->cloud->files['rg-media/media/post-images/nobodys-there.jpg'] = 'x';

    expect(array_map(fn (MediaLocation $file): string => "{$file->disk}:{$file->path}", app(MediaOrphanScanner::class)->scan()))
        ->toBe(['public:media/post-images/nobodys.jpg', 'media-public:media/post-images/nobodys-there.jpg']);
});

it('erases a picture from the store, both places', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $asset = uploadedPicture($this->admin);
    MediaVariant::factory()->named(MediaVariantName::PostFeed640)->create(['media_asset_id' => $asset->id, 'disk' => 'media-public', 'path' => 'media/post-images/640.webp']);
    $this->cloud->files['rg-media/media/post-images/640.webp'] = 'smaller';
    $this->cloud->files['rg-private/'.MediaLifecycleService::WITHDRAWN_DIRECTORY.'/'.$asset->path] = 'a copy a move left';

    $eraser = app(MediaEraser::class);
    expect($eraser->finish(DB::transaction(fn () => $eraser->record($asset, null))))->toBeTrue()
        ->and($this->cloud->files)->toBe([]);
});

it('connects a service from Settings → Media, and never shows a secret again', function () {
    $this->actingAs($this->admin);
    $page = Livewire::test(MediaStores::class)
        ->assertSeeInOrder(['This server', 'In use', 'Cloudflare R2', 'Connect', 'Bunny Storage', 'Backblaze B2'])
        ->call('edit', 'r2')
        ->set('form.endpoint', 'https://example.com')
        ->set('form.public_bucket', 'rg-media')
        ->set('form.private_bucket', 'rg-media')
        ->call('save')
        ->assertHasErrors(['form.endpoint', 'form.private_bucket', 'form.key', 'form.public_secret'])
        ->assertSee('Copy it from Cloudflare R2')
        ->set('form.endpoint', R2_ENDPOINT.'/rg-media')
        ->set('form.private_bucket', 'nobody-made-it')
        ->set('form.key', 'key-id')
        ->set('form.public_secret', 'the-secret')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('there is no such place in this account')
        ->set('form.private_bucket', 'rg-private')
        ->call('save')
        ->assertSet('editing', null)
        ->assertSee('Connected')
        ->assertDontSee('the-secret');

    // Opened again: the secret is said to be saved, and one left empty is kept.
    $page->call('edit', 'r2')
        ->assertSet('form.public_secret', '')
        ->assertSee('Saved. Leave empty to keep it.')
        ->assertDontSee('the-secret')
        ->set('form.key', 'another-key')
        ->call('save')
        ->assertSet('editing', null);
    expect(MediaStore::query()->sole()->credentials['private'])->toBe(['key' => 'another-key', 'secret' => 'the-secret']);

    $page->call('askToDisconnect', 'r2')->assertSee('The files there stay as they are.')->call('disconnect')->assertSet('disconnecting', null);
    expect(MediaStore::query()->count())->toBe(0);
    $page->call('edit', 'server')->assertNotFound();
});

it('asks for the keys again once they can’t be read, and takes them', function () {
    connectR2($this->admin);
    DB::table('media_stores')->update(['credentials' => 'encrypted with another application key']);
    $this->actingAs($this->admin);

    Livewire::test(MediaStores::class)
        ->call('edit', 'r2')
        ->assertSee('The saved keys can’t be read')
        ->assertDontSee('Saved. Leave empty to keep it.')
        ->assertSet('form.public_bucket', 'rg-media')
        ->set('form.key', 'key-id')
        ->call('save')
        ->assertHasErrors(['form.public_secret'])
        ->set('form.public_secret', 'typed again')
        ->call('save')
        ->assertSet('editing', null);
    expect(MediaStore::query()->sole()->credentials['public'])->toBe(['key' => 'key-id', 'secret' => 'typed again']);
});

it('asks for each Bunny zone’s own password, and for no key', function () {
    $this->actingAs($this->admin);

    Livewire::test(MediaStores::class)
        ->call('edit', 'bunny')
        ->assertSee('Storage zone for what everybody sees')
        ->assertDontSee('One that can read and write in these two places')
        ->set('form', ['endpoint' => 'https://de-s3.storage.bunnycdn.com', 'public_bucket' => 'zone-media', 'private_bucket' => 'zone-private', 'key' => '', 'public_secret' => 'one', 'private_secret' => 'another'])
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('problem', null);

    expect(MediaStore::query()->sole()->credentials)->toBe(['public' => ['key' => 'zone-media', 'secret' => 'one'], 'private' => ['key' => 'zone-private', 'secret' => 'another']])
        ->and(ProjectSettings::query()->find(1)?->media_store)->toBeNull();
});
