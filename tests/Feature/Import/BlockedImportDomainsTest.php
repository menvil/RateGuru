<?php

use App\Actions\Import\StoreImportedImageAction;
use App\Exceptions\Import\ImportDomainBlockedException;
use App\Filament\Pages\ProjectSettingsPage;
use App\Livewire\Feed\UploadPostForm;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Import\BlockedImportDomains;
use App\Support\Import\Dns\HostResolver;
use App\Support\Import\ImportHttpTransport;
use App\Support\Import\ImportTransportResponse;
use App\Support\Import\UrlImportValidator;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * The sites a link may not be imported from, named in Project settings:
 * nothing is fetched from them — the link itself or a redirect onto one —
 * and the author is told the site is not supported, as any other we cannot
 * take: no error is reported for it. (blockImportsFrom() is in tests/Pest.php.)
 */

it('keeps the domains an administrator typed as a list of plain domains, naming what is not one', function () {
    expect(BlockedImportDomains::parse("Example.com\nhttps://www.Pics.example.net/a/b?c=1, cdn.example.org/path\n\nexample.com\nnot-a-domain\ncom\nbad_host.com"))
        ->toBe([
            'domains' => ['example.com', 'pics.example.net', 'cdn.example.org'],
            'invalid' => ['not-a-domain', 'com', 'bad_host.com'],
        ]);
});

it('blocks a server by its bare address, typed or pasted as a link', function () {
    ['domains' => $domains, 'invalid' => $invalid] = BlockedImportDomains::parse("93.184.216.34\nhttp://93.184.216.4/a.jpg\n93.184.216\n300.1.1.1");
    blockImportsFrom(...$domains);

    expect($domains)->toBe(['93.184.216.34', '93.184.216.4'])
        ->and($invalid)->toBe(['93.184.216', '300.1.1.1'])
        ->and(fn () => app(UrlImportValidator::class)->validate('http://93.184.216.34/photo.jpg'))->toThrow(ImportDomainBlockedException::class)
        ->and(app(UrlImportValidator::class)->validate('http://93.184.216.35/photo.jpg')->ip)->toBe('93.184.216.35');
});

it('blocks a server\'s bare address written inside an IPv6 one, in a link and in a redirect', function (string $host) {
    bindFakeHostResolver();
    blockImportsFrom('93.184.216.34');
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        new ImportTransportResponse(302, ['location' => "http://{$host}/photo.jpg"], ''),
    ]));

    expect(fn () => app(UrlImportValidator::class)->validate("http://{$host}/photo.jpg"))->toThrow(ImportDomainBlockedException::class)
        ->and(fn () => app(StoreImportedImageAction::class)->download('https://cdn.example.com/a.jpg'))->toThrow(ImportDomainBlockedException::class)
        // Another address written the same way is taken as before.
        ->and(app(UrlImportValidator::class)->validate('http://[::ffff:93.184.216.35]/photo.jpg')->port)->toBe(80);
})->with([
    'dotted' => '[::ffff:93.184.216.34]',
    'in hexadecimal' => '[::FFFF:5db8:d822]',
    'through NAT64' => '[64:ff9b::5db8:d822]',
]);

it('keeps the commas of a pasted link\'s path and query, and still parts names and links at commas', function () {
    expect(BlockedImportDomains::parse('https://images.example/photos/a,other.example?x=1,2'))
        ->toBe(['domains' => ['images.example'], 'invalid' => []])
        ->and(BlockedImportDomains::parse('a.example,b.example,,https://c.example/x,y,https://d.example'))
        ->toBe(['domains' => ['a.example', 'b.example', 'c.example', 'd.example'], 'invalid' => []]);
});

it('blocks a domain and every host under it, never a name that only ends the same', function (string $host, bool $blocked) {
    blockImportsFrom('example.com');

    expect(app(BlockedImportDomains::class)->blocks($host))->toBe($blocked);
})->with([
    'the domain' => ['example.com', true],
    'a host under it' => ['cdn.example.com', true],
    'in capitals, with the root dot' => ['WWW.EXAMPLE.COM.', true],
    'a name that only ends the same' => ['notexample.com', false],
    'another site' => ['example.org', false],
]);

it('refuses a link to a blocked site before its name is even looked up', function () {
    blockImportsFrom('blocked.example');
    $resolver = new class implements HostResolver
    {
        /** @var list<string> */
        public array $looked = [];

        public function resolve(string $host): array
        {
            $this->looked[] = $host;

            return ['93.184.216.34'];
        }
    };
    app()->instance(HostResolver::class, $resolver);

    expect(fn () => app(UrlImportValidator::class)->validate('https://media.blocked.example/a.jpg'))
        ->toThrow(ImportDomainBlockedException::class)
        ->and($resolver->looked)->toBe([]);

    // Any other site is checked as before.
    app(UrlImportValidator::class)->validate('https://example.com/a.jpg');

    expect($resolver->looked)->toBe(['example.com']);
});

it('follows no redirect onto a blocked site', function () {
    bindFakeHostResolver(['blocked.example' => ['93.184.216.36']]);
    blockImportsFrom('blocked.example');
    $transport = new ScriptedImportHttpTransport([
        new ImportTransportResponse(302, ['location' => 'https://blocked.example/a.jpg'], ''),
    ]);
    app()->instance(ImportHttpTransport::class, $transport);

    expect(fn () => app(StoreImportedImageAction::class)->download('https://example.com/a.jpg'))
        ->toThrow(ImportDomainBlockedException::class)
        ->and(collect($transport->calls)->pluck('host')->all())->toBe(['example.com']);
});

it('tells the author a pasted link to a blocked site is not supported, fetching and reporting nothing', function () {
    bindFakeHostResolver();
    blockImportsFrom('example.com');
    Exceptions::fake();
    $transport = new ScriptedImportHttpTransport([]);
    app()->instance(ImportHttpTransport::class, $transport);

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://www.example.com/photo.jpg')
        ->assertHasErrors(['importedImageUrl'])
        ->assertSee(__('import.errors.domain_blocked'))
        ->set('title', 'A title')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.domain_blocked'));

    expect($transport->calls)->toBe([]);
    Exceptions::assertNothingReported();
});

it('takes a link to any other site as before', function () {
    // Where Livewire keeps its temporary uploads under test: the fetched picture's copy goes there.
    Storage::fake('tmp-for-tests');
    bindFakeHostResolver();
    blockImportsFrom('blocked.example');
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480)),
    ]));

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://example.com/photo.jpg')
        ->assertHasNoErrors('importedImageUrl')
        // Shown as the copy fetched for it, never the site's own address.
        ->assertSet('linkPreview.image', fn (string $preview): bool => str_contains($preview, 'preview-file'));
});

it('refuses a previewed page\'s picture once the page\'s site is blocked, though the picture is on another host', function () {
    // Where Livewire keeps its temporary uploads under test: the fetched picture's copy goes there.
    Storage::fake('tmp-for-tests');
    bindFakeHostResolver(['news.example.org' => ['93.184.216.40'], 'cdn.example.org' => ['93.184.216.41']]);
    // The page, then its picture, each fetched once, as the preview reads the link; nothing more is scripted.
    $transport = new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'text/html'], '<head><meta property="og:image" content="https://cdn.example.org/story.jpg"></head>'),
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480)),
    ]);
    app()->instance(ImportHttpTransport::class, $transport);

    $form = Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->call('previewLink', 'https://news.example.org/story')
        ->assertHasNoErrors()
        ->assertSet('linkPreview.image', fn (string $preview): bool => str_contains($preview, 'preview-file'));

    expect(collect($transport->calls)->map(fn ($target) => $target->url)->all())->toBe(['https://news.example.org/story', 'https://cdn.example.org/story.jpg']);

    // Blocked after the preview read it: its picture's host is not, and
    // the page is not read again on submit.
    blockImportsFrom('news.example.org');

    $form->set('title', 'A story')
        ->call('submit')
        ->assertSet('submitError', __('import.errors.domain_blocked'));

    expect(Post::query()->count())->toBe(0);
});

describe('in Project settings', function () {
    beforeEach(function () {
        $this->actingAs(User::factory()->admin()->create());
        ProjectSettings::factory()->create();
    });

    it('saves the blocked sites as plain domains, one a line', function () {
        Livewire::test(ProjectSettingsPage::class, ['tab' => 'features'])
            ->assertSeeHtml('data-testid="settings-blocked-import-domains"')
            ->set('data.blocked_import_domains', "https://www.Example.com/post/1\ncdn.example.net, example.com")
            ->dispatch('save-project-settings')
            ->assertHasNoErrors()
            ->assertSet('data.blocked_import_domains', "example.com\ncdn.example.net");

        expect(ProjectSettings::query()->sole()->blocked_import_domains)->toBe(['example.com', 'cdn.example.net'])
            ->and(app(ProjectSettingsManager::class)->current()->blockedImportDomains())->toBe(['example.com', 'cdn.example.net']);
    });

    it('names back what is not a domain, and saves nothing', function () {
        Livewire::test(ProjectSettingsPage::class, ['tab' => 'features'])
            ->set('data.blocked_import_domains', "example.com\nnot a domain")
            ->dispatch('save-project-settings')
            ->assertHasErrors(['data.blocked_import_domains'])
            ->assertSee('Not a domain: “not”, “a” and “domain”. Enter one a line, as example.com.');

        expect(ProjectSettings::query()->sole()->blocked_import_domains)->toBeNull();
    });

    it('never writes back a list it did not change, so one saved since is kept', function () {
        $page = Livewire::test(ProjectSettingsPage::class);
        ProjectSettings::query()->sole()->update(['blocked_import_domains' => ['example.com']]);

        $page->set('data.site_name', 'Pawrank')->dispatch('save-project-settings')->assertHasNoErrors();

        expect(ProjectSettings::query()->sole()->blocked_import_domains)->toBe(['example.com']);
    });
});
