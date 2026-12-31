<?php

use App\Livewire\Feed\PostFeed;
use App\Livewire\Posts\PostViewer;
use App\Models\Category;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingVote;
use App\Models\User;
use Database\Seeders\DefaultRatingConfigurationSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('renders post image when an image asset exists', function () {
    $post = Post::factory()->published()->withImage(path: 'posts/1/dish.jpg')->create([
        'title' => 'Dish',
    ]);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->toContain(Storage::disk('public')->url('posts/1/dish.jpg'));
});

it('renders image placeholder when there is no image asset', function () {
    $post = Post::factory()->published()->make([
        'image_asset_id' => null,
    ]);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->toContain('Post image');
});

it('renders post title and description', function () {
    $post = Post::factory()->published()->make([
        'title' => 'Sample Post',
        'description' => 'Creamy pasta with pepper',
    ]);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)
        ->toContain('Sample Post')
        ->toContain('Creamy pasta with pepper');
});

it('renders the standalone category as linked post metadata', function () {
    $category = Category::factory()->create([
        'name' => 'Desserts',
        'slug' => 'desserts',
    ]);
    $post = Post::factory()->published()->create(['category_id' => $category->id]);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post->load('category')]);

    expect($html)
        ->toContain('data-testid="post-card-category"')
        ->toContain('Desserts')
        ->toContain('wire:navigate')
        ->toContain('category%5B0%5D=desserts');
});

it('renders an inactive category as non-navigable post metadata', function () {
    $category = Category::factory()->inactive()->create([
        'name' => 'Archived',
        'slug' => 'archived',
    ]);

    $html = Blade::render(
        '<x-posts.category-link :category="$category" test-id="post-card-category" />',
        ['category' => $category],
    );

    expect($html)
        ->toContain('data-testid="post-card-category"')
        ->toContain('Archived')
        ->not->toContain('category%5B0%5D=archived')
        ->not->toContain('wire:navigate');
});

it('renders post description under the title before the image', function () {
    $post = Post::factory()->published()->withImage(path: 'posts/1/tacos.jpg')->create([
        'title' => 'Street Tacos',
        'description' => 'Corn tortillas, salsa, cilantro, and a street-food presentation',
    ]);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    $titlePosition = strpos($html, 'Street Tacos');
    $descriptionPosition = strpos($html, 'Corn tortillas, salsa, cilantro, and a street-food presentation');
    $imagePosition = strpos($html, Storage::disk('public')->url('posts/1/tacos.jpg'));

    expect($titlePosition)->not->toBeFalse()
        ->and($descriptionPosition)->not->toBeFalse()
        ->and($imagePosition)->not->toBeFalse()
        ->and($titlePosition)->toBeLessThan($descriptionPosition)
        ->and($descriptionPosition)->toBeLessThan($imagePosition);
});

it('renders mobile-safe post card structure', function () {
    $post = Post::factory()->published()->make([
        'title' => 'Very long dish title that should wrap safely on narrow screens',
        'description' => 'Compact mobile text should not force horizontal scrolling.',
    ]);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)
        ->toContain('overflow-hidden')
        ->toContain('break-words')
        ->toContain('flex-wrap')
        ->toContain('hover:bg-rg-cardHover')
        ->toContain('focus-visible:ring-rg-accent');
});

it('does not break when description is missing', function () {
    $post = Post::factory()->published()->make([
        'title' => 'Dish',
        'description' => null,
    ]);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->toContain('Dish');
});

it('renders post stats area', function () {
    $post = Post::factory()->published()->make([
        'upvotes_count' => 12,
        'downvotes_count' => 3,
        'comments_count' => 5,
    ]);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)
        ->toContain('9')
        ->toContain('5 comments');
});

it('writes the post\'s counts as the reader\'s language does', function () {
    app()->setLocale('de');
    $post = Post::factory()->published()->make([
        'upvotes_count' => 5700,
        'downvotes_count' => 22,
        'comments_count' => 1234,
    ]);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    // Its score, its comments, and the comments as read out.
    expect($html)
        ->toContain('5.678')
        ->toContain('<span data-comments-count>1.234</span>')
        ->toContain('1.234 Kommentare');
});

it('renders post author area', function () {
    $user = User::factory()->make([
        'name' => 'Demo Chef',
        'username' => 'demo_chef',
    ]);

    $post = Post::factory()->published()->make(['title' => 'Dish']);
    $post->setRelation('user', $user);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)
        ->toContain('Demo Chef')
        ->toContain('@demo_chef');
});

it('draws the author\'s picture at the size a post\'s own page draws it', function () {
    $post = Post::factory()->published()->create();

    $card = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);
    $page = $this->get(route('posts.show', $post))->getContent();
    $author = fn (string $html, string $row): string => substr($html, strpos($html, $row), 1600);

    expect($author($card, 'flex min-w-0 items-start gap-3'))->toContain('size-9 text-sm')
        ->and($author($page, 'data-testid="post-show-meta"'))->toContain('size-9 text-sm');
});

it('post card dispatches select post event with post id', function () {
    $post = Post::factory()->published()->create();

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)
        ->toContain("select-post', { postId: {$post->id} }")
        ->toContain('post-card-voting')
        ->toContain('grid-cols-[32px_minmax(0,1fr)]');
});

it('puts a card\'s votes in its bottom row, the post across the card\'s whole width, when Project settings say so', function () {
    $post = Post::factory()->published()->create(['upvotes_count' => 3, 'downvotes_count' => 1]);
    putFeedVotesUnderPost();

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);
    $footer = substr($html, strpos($html, '<footer'));

    expect($html)->toContain('grid-cols-1')
        ->not->toContain('grid-cols-[32px_minmax(0,1fr)]')
        ->and(substr_count($html, 'data-testid="post-card-voting"'))->toBe(1)
        // In one row, as under a post on its page, ahead of comments and sharing; still the card's own, for the list's
        // one voting to draw anew.
        ->and($footer)->toContain('data-testid="post-card-voting" data-card-arrows')
        ->toContain('data-testid="post-voting-pill"')
        ->not->toContain('data-testid="post-voting-rail"')
        ->toContain('x-on:click.stop="castVote(\'up\')"')
        ->and(strpos($footer, 'data-testid="post-card-voting"'))->toBeLessThan(strpos($footer, 'data-comments-count'))
        ->and($footer)->toContain('data-testid="post-upvote-count-'.$post->id.'"');
});

it('keeps an unsaved preview\'s votes in its bottom row too, when Project settings put them there', function () {
    putFeedVotesUnderPost();

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => Post::factory()->published()->make()]);

    expect($html)->toContain('grid-cols-1')
        ->and(substr($html, strpos($html, '<footer')))->toContain('data-testid="post-card-voting"');
});

it('post card uses a null select post id for unsaved previews', function () {
    $post = Post::factory()->published()->make();

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->toContain("select-post', { postId: null }");
});

it('renders report button in post card menu for persisted posts', function () {
    $post = Post::factory()->published()->create();

    $html = Blade::render('<x-feed.post-card :post="$post" :can-report-post="true" />', ['post' => $post]);

    expect($html)
        ->toContain('data-testid="post-card-report"')
        ->toContain('Report')
        ->toContain('text-rg-dangerText')
        ->toContain('hover:bg-rg-dangerSoft');
});

it('renders feed card vote error placeholder below footer actions', function () {
    $post = Post::factory()->published()->create();

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    // The card's own data hears the page's refused votes (post-card.js), for its own post.
    expect($html)
        ->toContain('x-data="rgPostCard('.$post->id.', false)"')
        ->toContain('data-testid="post-card-vote-error"')
        ->toContain('postVoteError')
        ->and(file_get_contents(resource_path('js/post-card.js')))
        ->toContain("listen('post-vote-error'")
        ->toContain('this.postVoteError = event.detail.message');
});

it('says which card is the post open in the drawer, not only shows it', function (bool $selected) {
    $post = Post::factory()->published()->create();

    // Said by the card's one control, its title's link, which is what a screen reader lands on.
    $open = livewireDom(Blade::render('<x-feed.post-card :post="$post" :selected="$selected" />', ['post' => $post, 'selected' => $selected]))
        ->query("//*[@data-testid='post-card']//a[@data-testid='post-card-link']")->item(0);

    // Left out, not empty, on a card that is not the open post.
    expect($open->hasAttribute('aria-current'))->toBe($selected)
        ->and($open->getAttribute('aria-current'))->toBe($selected ? 'true' : '')
        // Kept true to the selection as it changes, without the list being drawn again.
        ->and($open->getAttribute('x-bind:aria-current'))->toBe("selected ? 'true' : null");
})->with(['the open post' => true, 'another post' => false]);

it('clears its vote error once a vote on its post goes through', function () {
    $post = Post::factory()->published()->create();

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->toContain('x-data="rgPostCard('.$post->id.', false)"')
        ->and(file_get_contents(resource_path('js/post-card.js')))
        ->toMatch("/listen\\('post-voted', \\(event\\) => \\{\\s*if \\(event\\.detail\\.postId === postId\\) \\{\\s*this\\.postVoteError = '';/");
});

it('does not render report button for unsaved post preview', function () {
    $this->actingAs(User::factory()->create());

    $post = Post::factory()->published()->make(['title' => 'Preview dish']);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)
        ->toContain('Preview dish')
        ->not->toContain('data-testid="post-card-report"');
});

it('does not render report button for the post owner', function () {
    $owner = User::factory()->create();
    $post = Post::factory()->published()->for($owner)->create();

    $this->actingAs($owner);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->not->toContain('data-testid="post-card-report"');
});

it('renders delete action in the post card menu for the owner', function () {
    $post = Post::factory()->published()->create();

    $html = Blade::render('<x-feed.post-card :post="$post" :can-delete-post="true" />', ['post' => $post]);

    expect($html)
        ->toContain('data-testid="post-card-delete"')
        ->toContain('Delete post')
        ->toContain("delete-post', { postId: {$post->id} }");
});

it('places post card actions menu in the footer row', function () {
    $post = Post::factory()->published()->create();

    $html = Blade::render('<x-feed.post-card :post="$post" :can-delete-post="true" />', ['post' => $post]);

    expect($html)
        ->toContain('justify-between')
        ->toContain('bottom-full inset-e-0')
        ->toContain('aria-label="Post actions"');
});

it('does not show no actions fallback when moderation actions may render', function () {
    $post = Post::factory()->published()->create();

    $html = Blade::render('<x-feed.post-card :post="$post" :can-moderate-post="true" />', ['post' => $post]);

    expect($html)
        ->toContain('post-card-moderation')
        ->not->toContain('No actions');
});

it('hides save action from guests on feed cards', function () {
    $post = Post::factory()->published()->create();

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)
        ->not->toContain('data-testid="save-post-button"')
        ->not->toContain('>Save<');
});

it('does not render delete action in the post card menu for another user', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    $this->actingAs($user);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->not->toContain('data-testid="post-card-delete"');
});

it('renders every supplied rating group in post card for persisted posts', function () {
    $post = Post::factory()->published()->create();
    $group = RatingGroup::factory()->create([
        'key' => 'confidence',
        'label' => 'Confidence',
    ]);
    $group->options()->createMany([
        ['key' => 'low', 'label' => 'Low', 'sort_order' => 10],
        ['key' => 'high', 'label' => 'High', 'sort_order' => 20],
    ]);
    $ratingGroups = new Collection([$group->load('options')]);

    $html = Blade::render(
        '<x-feed.post-card :post="$post" :rating-groups="$ratingGroups" />',
        compact('post', 'ratingGroups'),
    );

    expect($html)
        ->toContain('post-card-rating-confidence')
        ->toContain('rating-voting-confidence-'.$post->id)
        ->toContain('Confidence');
});

it('answers a card\'s question through its row: one binding waits and one listener hears all its answers', function () {
    $post = Post::factory()->published()->create();
    $group = RatingGroup::factory()->create(['key' => 'confidence', 'label' => 'Confidence']);
    $options = $group->options()->createMany([
        ['key' => 'low', 'label' => 'Low', 'sort_order' => 10],
        ['key' => 'mid', 'label' => 'Mid', 'sort_order' => 20],
        ['key' => 'high', 'label' => 'High', 'sort_order' => 30],
    ]);
    $ratingGroups = new Collection([$group->load('options')]);
    $this->actingAs(User::factory()->create());

    $page = livewireDom(Blade::render('<x-feed.post-card :post="$post" :rating-groups="$ratingGroups" />', compact('post', 'ratingGroups')));
    $row = "//*[@data-testid='rating-option-{$post->id}-list']/fieldset";
    $buttons = collect($page->query($row.'/button'));

    // No group of its own to assistive technology, as the row it replaced.
    expect($page->query($row)->item(0)?->getAttribute('role'))->toBe('none')
        ->and($page->query($row)->item(0)?->getAttribute('x-bind:disabled'))->toBe("answerPending['confidence'] === true")
        ->and($page->query($row)->item(0)?->getAttribute('x-on:click'))->toBe("answerPressed(\$event, 'confidence')")
        // Each answer names itself by its value, and carries no Alpine of its own.
        ->and($buttons->map(fn (DOMElement $button): string => $button->getAttribute('value'))->all())->toBe($options->map(fn ($option): string => (string) $option->id)->all())
        ->and($buttons->filter(fn (DOMElement $button): bool => collect($button->attributes)->contains(fn (DOMAttr $attribute): bool => str_starts_with($attribute->name, 'x-')))->all())->toBe([])
        ->and(file_get_contents(resource_path('js/post-card.js')))->toContain("closest('button[value]')")
        ->toContain('this.answerQuestion?.(key, Number(button.value))');
});

it('renders feed card rating histogram via preloaded state after the current user votes', function () {
    $this->seed(DefaultRatingConfigurationSeeder::class);

    $user = User::factory()->create();
    $post = Post::factory()->published()->create();
    $type = RatingGroup::query()->where('key', 'type')->firstOrFail();
    [$typeA, $typeB] = $type->options()->ordered()->get()->all();

    RatingVote::factory()->count(2)->for($post)->for($type, 'group')->for($typeA, 'option')->create();
    RatingVote::factory()->count(2)->for($post)->for($type, 'group')->for($typeB, 'option')->create();
    RatingVote::factory()->for($post)->for($type, 'group')->for($typeA, 'option')->create(['user_id' => $user->id]);

    $this->actingAs($user);

    $html = Livewire::actingAs($user)
        ->test(PostFeed::class)
        ->html();

    // binary type group → 60% (3) / 40% (2)
    expect($html)
        ->toContain('60% (3)')
        ->toContain('40% (2)');
});

it('does not render rating histogram before the current user votes', function () {
    $this->seed(DefaultRatingConfigurationSeeder::class);

    $post = Post::factory()->published()->create();

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    // No selected option → buttons shown, not the results block
    expect($html)->not->toContain('rating-option-'.$post->id.'-results');
});

it('does not break rendering on an unsaved post', function () {
    $post = Post::factory()->published()->make();

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->toContain('post-card');
    // Unsaved posts must not render interactive Livewire rating components.
    expect($html)->not->toContain('post-card-rating-');
});

it('keeps post card free of service locator vote and authorization queries', function () {
    $component = file_get_contents(app_path('View/Components/Feed/PostCard.php'));
    $view = file_get_contents(resource_path('views/components/feed/post-card.blade.php'));

    expect($view)
        ->not->toContain('PostVoteResultService')
        ->not->toContain('app(');

    expect($component)
        ->not->toContain('PostVoteResultService')
        ->not->toContain('auth()')
        ->not->toContain('app(');
});

it('renders save button on post card when feature is enabled', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);

    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    $this->actingAs($user);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->toContain('data-testid="save-post-button"');
});

it('hides save button on post card when feature is disabled', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => false]]);

    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    $this->actingAs($user);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->not->toContain('data-testid="save-post-button"');
});

it('does not crop the feed post image to a fixed aspect ratio', function () {
    $post = Post::factory()->published()->withImage(path: 'posts/1/dish.jpg')->create([
        'title' => 'Dish',
    ]);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)
        ->toContain(Storage::disk('public')->url('posts/1/dish.jpg'))
        ->toContain('object-contain')
        ->not->toContain('aspect-[16/10]')
        ->not->toContain('object-cover');
});

it('opens a card\'s picture in the page\'s one viewer, drawn there with contain behavior', function () {
    $post = Post::factory()->published()->withImage(path: 'posts/1/dish.jpg')->create([
        'title' => 'Dish',
    ]);

    $card = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);
    $html = Livewire::test(PostViewer::class)->call('show', $post->id, 1)->html();

    expect($card)->toContain(e("\$dispatch('open-post-viewer', { postId: {$post->id}, title: "))
        ->not->toContain('data-testid="post-card-fullscreen-image"')
        ->and($html)
        ->toContain('data-testid="post-card-fullscreen-image"')
        // Capped at 80vh, and at the room the viewer measured below the app header.
        ->toContain('max-h-[min(80vh,calc(var(--rg-modal-height,100dvh)-3rem-var(--rg-modal-chrome,5.75rem)))]')
        ->toContain('object-contain');
});

it('lazy loads the feed image by default and eager loads it when marked as the first card', function () {
    $post = Post::factory()->published()->withImage(path: 'posts/1/dish.jpg')->create([
        'title' => 'Dish',
    ]);

    $lazyHtml = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);
    $eagerHtml = Blade::render('<x-feed.post-card :post="$post" :eager-image="true" />', ['post' => $post]);

    // The card draws its picture alone: the full-screen one is the page's viewer's.
    expect(substr_count($lazyHtml, 'loading="lazy"'))->toBe(1);
    expect(substr_count($eagerHtml, 'loading="lazy"'))->toBe(0);
});

it('resolves post author avatar via the resolved avatar accessor', function () {
    $author = User::factory()->withAvatar()->create([
        'name' => 'Demo Chef',
        'username' => 'demo_chef',
    ]);

    $post = Post::factory()->published()->make(['title' => 'Dish']);
    $post->setRelation('user', $author);

    $html = Blade::render('<x-feed.post-card :post="$post" />', ['post' => $post]);

    expect($html)->toContain($author->resolved_avatar_url);
});
