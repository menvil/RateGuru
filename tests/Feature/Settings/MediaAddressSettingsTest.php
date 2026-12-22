<?php

use App\Enums\MediaVisibility;
use App\Filament\Pages\ProjectSettingsPage;
use App\Models\MediaAsset;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaUrlResolver;
use App\Support\Media\MediaAddress;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * Settings → Media: the address every public file is served from, asked for a real picture before it
 * is saved, since the whole site's pictures move to it at once.
 */

beforeEach(function () {
    Storage::fake('public');
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->admin()->create());
});

/** A public picture of the site, its file on the disk. */
function publicPicture(string $contents = 'a picture'): MediaAsset
{
    $asset = MediaAsset::factory()->create(['disk' => 'public', 'visibility' => MediaVisibility::Public]);
    Storage::disk('public')->put($asset->path, $contents);

    return $asset;
}

it('serves every file from the disk’s own address until an administrator names another', function () {
    ProjectSettings::factory()->create();
    $location = new MediaLocation('public', 'media/post-images/dish.jpg');

    expect(app(ProjectSettingsManager::class)->current()->mediaUrl())->toBeNull()
        ->and(app(MediaUrlResolver::class)->publicUrl($location, MediaVisibility::Public))->toBe(Storage::disk('public')->url('media/post-images/dish.jpg'));

    $this->get(route('feed'))->assertOk()->assertDontSee('rel="preconnect"', escape: false);
});

it('serves the public disk from the media address, under the same path, and no other disk', function () {
    ProjectSettings::factory()->create(['media_url' => 'https://media.example.test']);
    config(['filesystems.disks.elsewhere' => ['driver' => 'local', 'root' => storage_path('app/elsewhere'), 'url' => 'https://elsewhere.example.test']]);

    $urls = app(MediaUrlResolver::class);

    expect($urls->publicUrl(new MediaLocation('public', 'media/post-images/dish.jpg'), MediaVisibility::Public))->toBe('https://media.example.test/media/post-images/dish.jpg')
        ->and($urls->publicUrlOrNull(new MediaLocation('public', 'media/post-images/dish.jpg'), MediaVisibility::Private))->toBeNull()
        ->and($urls->publicUrl(new MediaLocation('elsewhere', 'dish.jpg'), MediaVisibility::Public))->toBe('https://elsewhere.example.test/dish.jpg');

    $this->get(route('feed'))->assertOk()->assertSee('<link rel="preconnect" href="https://media.example.test">', escape: false);
});

it('saves an address that gives the site’s own picture, asked for as a page of the site would ask', function () {
    ProjectSettings::factory()->create();
    config(['app.url' => 'https://site.example.test']);
    $asset = publicPicture();
    Http::fake(['https://media.example.test/*' => Http::response('a picture', 200, ['Access-Control-Allow-Origin' => '*'])]);

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->assertSee('Media address')
        ->set('data.media_url', ' HTTPS://Media.example.test/ ')
        ->dispatch('save-project-settings')
        ->assertHasNoErrors()
        ->assertSet('data.media_url', 'https://media.example.test');

    expect(ProjectSettings::query()->sole()->media_url)->toBe('https://media.example.test');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === "https://media.example.test/{$asset->path}"
        && $request->hasHeader('Origin', 'https://site.example.test'));
});

it('keeps the address as it was when the new one does not give the picture', function (array $answer, string $problem) {
    ProjectSettings::factory()->create();
    publicPicture();
    Http::fake(['*' => Http::response(...$answer)]);

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->set('data.media_url', 'https://media.example.test')
        ->dispatch('save-project-settings')
        ->assertHasErrors(['data.media_url'])
        ->assertSee($problem);

    expect(ProjectSettings::query()->sole()->media_url)->toBeNull();
})->with([
    'no such file' => [['', 404], 'not with this site’s pictures: HTTP 404'],
    'a redirect' => [['', 301, ['Location' => 'https://example.test']], 'not with this site’s pictures: HTTP 301'],
    'another file' => [['a different picture', 200, ['Access-Control-Allow-Origin' => '*']], 'gives another file'],
    'closed to the site’s pages' => [['a picture', 200], 'does not let the site’s pages read its pictures'],
]);

it('says when nothing answers at the address', function () {
    ProjectSettings::factory()->create();
    publicPicture();
    Http::fake(fn () => throw new ConnectionException('cURL error 60: certificate'));

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->set('data.media_url', 'https://media.example.test')
        ->dispatch('save-project-settings')
        ->assertHasErrors(['data.media_url'])
        ->assertSee('Nothing answers at this address over HTTPS');
});

it('compares with a picture whose file is there, and on a site with none asks only that the host answers', function () {
    ProjectSettings::factory()->create();
    Http::fake(['*' => Http::response('', 404)]);

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->set('data.media_url', 'https://media.example.test')
        ->dispatch('save-project-settings')
        ->assertHasNoErrors();

    $asset = publicPicture();
    MediaAsset::factory()->create(['disk' => 'public', 'visibility' => MediaVisibility::Public]);

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->set('data.media_url', 'https://media2.example.test')
        ->dispatch('save-project-settings')
        ->assertHasErrors(['data.media_url'])
        ->assertSee($asset->path);
});

it('takes no address on trust when the site has pictures and none of their files is there to compare with', function () {
    ProjectSettings::factory()->create();
    MediaAsset::factory()->create(['disk' => 'public', 'visibility' => MediaVisibility::Public]);
    Http::fake(['*' => Http::response('', 404)]);

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->set('data.media_url', 'https://media.example.test')
        ->dispatch('save-project-settings')
        ->assertHasErrors(['data.media_url'])
        ->assertSee('there is nothing to compare the address with');
});

it('saves the other settings, and an emptied address, without asking the saved one', function () {
    ProjectSettings::factory()->create(['media_url' => 'https://media.example.test']);
    publicPicture();
    Http::fake(fn () => throw new ConnectionException('down'));

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->set('data.site_name', 'Renamed')
        ->dispatch('save-project-settings')
        ->assertHasNoErrors()
        ->set('data.media_url', '')
        ->dispatch('save-project-settings')
        ->assertHasNoErrors();

    expect(ProjectSettings::query()->sole())->site_name->toBe('Renamed')->media_url->toBeNull();
    Http::assertNothingSent();
});

it('takes https and a host, and nothing more', function (string $typed, ?string $kept) {
    expect(MediaAddress::normalise($typed))->toBe($kept);
})->with([
    ['https://media.example.com', 'https://media.example.com'],
    ['https://media.rateguru.staging.example.co/', 'https://media.rateguru.staging.example.co'],
    ['http://media.example.com', null],
    ['media.example.com', null],
    ['https://media.example.com/files', null],
    ['https://media.example.com:8443', null],
    ['https://user@media.example.com', null],
    ['https://media.example.com?a=b', null],
    ['https://localhost', null],
    ['https://127.0.0.1', null],
    ["https://media.example.com\n", 'https://media.example.com'],
    ["https://media.example.com\nx", null],
    ['https://-media.example.com', null],
    'longer than the column holds' => ['https://'.str_repeat('a.', 124).'example', null],
]);
