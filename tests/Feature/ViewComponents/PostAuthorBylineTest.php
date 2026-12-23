<?php

use App\Models\Post;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

it('draws the author on a feed card, a post\'s page and its panel from the one byline', function () {
    $views = [
        'components/feed/post-card.blade.php' => true,
        'livewire/posts/post-show.blade.php' => false,
        'livewire/feed/post-drawer-content.blade.php' => false,
    ];

    foreach ($views as $view => $inCard) {
        preg_match_all('/<x-posts\.author-byline\b[^>]*>/', File::get(resource_path('views/'.$view)), $bylines);

        expect($bylines[0])->toHaveCount(1)
            ->and($bylines[0][0])->toMatch('/:post="\$post"/')
            ->and(preg_match('/\bin-card\b/', $bylines[0][0]))->toBe($inCard ? 1 : 0);
    }

    // The byline's own line, "@name · time of the post", in no other public view: a copy is a byline that drifts.
    // Blade comments aside, and the admin panel's views, which keep to a design system of their own.
    $writers = collect(File::allFiles(resource_path('views')))
        ->reject(fn ($file): bool => preg_match('#^(filament|livewire/admin|components/admin)/#', $file->getRelativePathname()) === 1)
        ->filter(fn ($file): bool => preg_match(
            '/[\'"]\s*·\s*[\'"].{0,80}?published_at\??->diffForHumans\(/s',
            preg_replace('/\{\{--.*?--\}\}/s', '', $file->getContents()),
        ) === 1)
        ->map(fn ($file): string => $file->getRelativePathname())
        ->values()
        ->all();

    expect($writers)->toBe(['components/posts/author-byline.blade.php']);
});

it('links an author with a public name to their profile, with their level, @name and the time', function () {
    Carbon::setTestNow('2026-12-20 12:00:00');
    $author = User::factory()->create(['name' => 'Demo Chef', 'username' => 'demo_chef']);
    $post = Post::factory()->published()->for($author)->create(['published_at' => now()->subHours(3)]);

    $html = Blade::render('<x-posts.author-byline :post="$post" />', ['post' => $post]);
    $profile = route('profile.show', 'demo_chef');

    expect(substr_count($html, 'href="'.$profile.'"'))->toBe(2)
        ->and($html)->toContain('>Demo Chef</a>')
        ->toContain('<bdi>@demo_chef</bdi>')
        ->toContain(' · 3 hours ago')
        ->toContain('text-sm font-semibold')
        ->not->toContain('x-on:click.stop')
        ->not->toContain('flex-1');
});

it('keeps a feed card\'s click off the author\'s links, and sets the name a size smaller there', function () {
    $post = Post::factory()->published()->for(User::factory()->create(['username' => 'demo_chef']))->create();

    $html = Blade::render('<x-posts.author-byline :post="$post" in-card />', ['post' => $post]);

    expect(substr_count($html, 'x-on:click.stop'))->toBe(2)
        ->and($html)->toContain('text-[13px] font-semibold')
        ->toContain('class="min-w-0 flex-1"');
});

it('names an author without a public name, or a post without one, with no link', function () {
    $nameless = Post::factory()->published()->for(User::factory()->create(['name' => 'No Handle', 'username' => null]))->create();
    $orphan = Post::factory()->published()->make();
    $orphan->setRelation('user', null);

    $named = Blade::render('<x-posts.author-byline :post="$post" />', ['post' => $nameless]);
    $unknown = Blade::render('<x-posts.author-byline :post="$post" />', ['post' => $orphan]);

    expect($named)->toContain('No Handle')->not->toContain('<a ')->not->toContain('<bdi>')
        ->and($unknown)->toContain(__('ui.user.unknown'))->not->toContain('<a ');
});

it('gives the time alone to an author without a public name, and no time to a post not yet published', function () {
    Carbon::setTestNow('2026-12-20 12:00:00');
    $author = User::factory()->create(['name' => 'No Handle', 'username' => null]);
    $published = Post::factory()->published()->for($author)->create(['published_at' => now()->subHours(3)]);
    $unpublished = Post::factory()->for($author)->create(['published_at' => null]);

    $timeAlone = Blade::render('<x-posts.author-byline :post="$post" />', ['post' => $published]);
    $noTime = Blade::render('<x-posts.author-byline :post="$post" />', ['post' => $unpublished]);

    expect($timeAlone)->toContain('3 hours ago')->not->toContain('·')
        ->and($noTime)->toContain('No Handle')->not->toContain('ago');
});
